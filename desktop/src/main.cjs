const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { app, BrowserWindow, ipcMain, Menu, nativeImage, powerMonitor, safeStorage, Tray } = require('electron');
const { ActivityEngine } = require('./activity-engine.cjs');
const { ActivityStore } = require('./activity-store.cjs');
const { classifyInactivity } = require('./activity-classifier.cjs');
const { CredentialStore } = require('./credential-store.cjs');
const { DesktopApiClient } = require('./desktop-api-client.cjs');
const { loadOrCreateDeviceUuid } = require('./device-identity.cjs');
const { parseDeepLink, registerProtocolHandling } = require('./deep-link.cjs');
const { nextBackoffCap, jitteredBackoff } = require('./retry-backoff.cjs');
const { DesktopSessionLifecycle } = require('./session-lifecycle.cjs');
const { shouldContinueForNewSession } = require('./session-shutdown.cjs');
const { enableWindowsSignInStartup } = require('./windows-startup.cjs');

const OFFLINE_WINDOW_MS = 5 * 60 * 1000;
const INITIAL_HEARTBEAT_RETRY_MS = 5000;
const MAX_HEARTBEAT_RETRY_MS = 120000;
const INITIAL_SYNC_RETRY_MS = 30000;
const MAX_SYNC_RETRY_MS = 300000;
const MAX_LEASE_BATCH_SIZE = 50;
const MAX_BATCHES_PER_SYNC = 10;
let windowRef;
let trayRef;
let store;
let engine;
let apiClient;
let credentialStore;
let credentials;
let sessionLifecycle;
let deviceUuid;
let intervalTimer;
let heartbeatTimer;
let syncTimer;
let syncRetryCapMs = INITIAL_SYNC_RETRY_MS;
let heartbeatInFlight = false;
let syncInFlight;
let heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
let collectionPaused = false;
let networkState = 'offline';
let lastMessage = '';
let idleThresholdSeconds = 300;
let sampleIntervalSeconds = 5;
let settingsPath;
let shutdownPromise;
let allowQuit = false;
let leaseExpiryTimer;
let sessionGeneration = 0;
const pendingDeepLinks = [];

function queueDeepLink(url) {
  if (!parseDeepLink(url)) return;
  if (!sessionLifecycle) {
    if (pendingDeepLinks.length < 5) pendingDeepLinks.push(url);
    return;
  }
  void handleDeepLink(url);
}

function showWindow() {
  if (!windowRef) return buildWindow();
  if (windowRef.isMinimized()) windowRef.restore();
  windowRef.show();
  windowRef.focus();
}

const protocolRegistration = registerProtocolHandling(app, {
  onDeepLink: queueDeepLink,
  onActivate: showWindow,
});
if (!protocolRegistration.primary) app.quit();
if (protocolRegistration.initialLink) queueDeepLink(protocolRegistration.initialLink);

function isTrustedRenderer(event) {
  return windowRef !== undefined && event.sender === windowRef.webContents
    && event.senderFrame?.url === windowRef.webContents.getURL();
}

function utcMicros(value) {
  return new Date(value).toISOString().replace(/\.(\d{3})Z$/, (_match, millis) => `.${millis}000Z`);
}

function api() {
  if (!apiClient) apiClient = new DesktopApiClient(process.env.EEV_API_BASE_URL);
  return apiClient;
}

function snapshot() {
  const status = engine?.status() ?? { tracking: false, eligible: false, suspended: false, screenLocked: false, state: null };
  return {
    ...status,
    paired: Boolean(credentials?.accessToken),
    credentialEncryptionAvailable: credentialStore?.available() === true,
    deviceUuid,
    deviceId: credentials?.deviceId ?? null,
    sessionBound: Number.isInteger(credentials?.systemAccessSessionId),
    networkState,
    collectionPaused,
    idleThresholdSeconds,
    sampleIntervalSeconds,
    lastMessage,
    recentIntervals: store?.recent(20) ?? [],
  };
}

function publish() {
  if (windowRef && !windowRef.isDestroyed()) windowRef.webContents.send('desktop:status', snapshot());
  updateTray();
}

function saveCredentials() {
  if (credentials) credentialStore.save(credentials);
}

function validLease(lease, deviceId) {
  if (!lease || Number(lease.device_id) !== Number(deviceId)
    || !Number.isInteger(Number(lease.employee_id))
    || !Number.isInteger(Number(lease.system_access_session_id))
    || !Number.isInteger(Number(lease.attendance_session_id))
    || !Number.isInteger(Number(lease.attendance_day_id))
    || !Number.isInteger(Number(lease.work_mode_interval_id))
    || typeof lease.lease_id !== 'string' || typeof lease.signature !== 'string') return false;
  const issued = Date.parse(lease.issued_at_utc);
  const expires = Date.parse(lease.expires_at_utc);
  const now = Date.now();
  return Number.isFinite(issued) && Number.isFinite(expires)
    && issued <= now
    && expires > now
    && expires > issued
    && expires - issued <= OFFLINE_WINDOW_MS;
}

function applyLease(lease) {
  if (!credentials || !validLease(lease, credentials.deviceId)
    || Number(lease.system_access_session_id) !== Number(credentials.systemAccessSessionId)
    || Number(lease.employee_id) !== Number(credentials.employeeId)) {
    if (credentials) credentials.offlineAuthorization = null;
    saveCredentials();
    engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
    return false;
  }
  credentials.offlineAuthorization = lease;
  saveCredentials();
  engine.setEligibility({
    authorized: !collectionPaused,
    connected: true,
    workMode: 'SYSTEM_WORK',
    sessionId: String(lease.attendance_session_id),
    authorization: {
      serverSessionId: String(lease.attendance_session_id),
      attendanceDayId: String(lease.attendance_day_id),
      workModeIntervalId: String(lease.work_mode_interval_id),
      offlineLease: lease,
    },
  });
  scheduleLeaseExpiry(lease);
  return !collectionPaused;
}

function applyStoredLease() {
  const lease = credentials?.offlineAuthorization;
  if (validLease(lease, credentials?.deviceId)) return applyLease(lease);
  if (credentials && lease) {
    credentials.offlineAuthorization = null;
    saveCredentials();
  }
  engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  return false;
}

function sample() {
  if (!engine) return;
  if (collectionPaused || !engine.eligibility) {
    publish();
    return;
  }
  let state = 'unknown';
  try {
    const reportedState = powerMonitor.getSystemIdleState(idleThresholdSeconds);
    const measured = classifyInactivity(powerMonitor.getSystemIdleTime(), idleThresholdSeconds, {
      screenLocked: engine.screenLocked,
      suspended: engine.suspended,
    });
    state = reportedState === measured ? measured : 'unknown';
  } catch {
    state = 'unknown';
  }
  engine.sample(state, new Date(), Number(process.hrtime.bigint() / 1_000_000n));
  publish();
}

function resetSampler() {
  if (intervalTimer) clearInterval(intervalTimer);
  intervalTimer = setInterval(sample, sampleIntervalSeconds * 1000);
  sample();
}

function buildWindow() {
  windowRef = new BrowserWindow({
    width: 900,
    height: 760,
    minWidth: 720,
    minHeight: 620,
    show: false,
    backgroundColor: '#f4f6f8',
    webPreferences: {
      preload: path.join(__dirname, 'preload.cjs'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webviewTag: false,
    },
  });
  windowRef.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
  windowRef.webContents.on('will-navigate', (event, url) => {
    if (url !== windowRef.webContents.getURL()) event.preventDefault();
  });
  windowRef.webContents.on('will-redirect', (event) => event.preventDefault());
  windowRef.once('ready-to-show', () => windowRef.show());
  windowRef.on('close', (event) => {
    if (!allowQuit) {
      event.preventDefault();
      windowRef.hide();
    }
  });
  windowRef.on('closed', () => { windowRef = undefined; });
  windowRef.loadFile(path.join(__dirname, 'index.html'));
}

function trayStatus() {
  const status = engine?.status();
  if (status?.tracking) return status.state === 'idle' ? 'Tracking: no input observed' : 'Tracking: input observed';
  if (status?.suspended) return 'Paused: system suspended';
  if (status?.screenLocked) return 'Paused: screen locked';
  return credentials?.accessToken ? 'Paused: awaiting server authorization' : 'Not paired';
}

function updateTray() {
  if (!trayRef) return;
  const label = trayStatus();
  trayRef.setToolTip(`EEV Workforce — ${label}`);
  trayRef.setContextMenu(Menu.buildFromTemplate([
    { label, enabled: false },
    { type: 'separator' },
    { label: 'Open companion', click: showWindow },
    {
      label: collectionPaused ? 'Resume collection' : 'Pause collection',
      enabled: Boolean(credentials?.accessToken),
      click: () => {
        collectionPaused = !collectionPaused;
        if (collectionPaused) engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
        else scheduleHeartbeat(0);
        lastMessage = collectionPaused ? 'Collection paused by the employee.' : 'Checking current server authorization.';
        publish();
      },
    },
    { type: 'separator' },
    { label: 'Quit', click: () => { void requestQuit('user_quit'); } },
  ]));
}

function buildTray() {
  if (trayRef) return;
  trayRef = new Tray(nativeImage.createFromPath(path.join(__dirname, 'tray-icon.png')));
  trayRef.on('click', showWindow);
  updateTray();
}

function requestQuit(reason = 'application_exit', { clearSession = false } = {}) {
  if (shutdownPromise) return shutdownPromise;
  const closingGeneration = sessionGeneration;
  shutdownPromise = (async () => {
    if (intervalTimer) clearInterval(intervalTimer);
    if (heartbeatTimer) clearTimeout(heartbeatTimer);
    if (syncTimer) clearTimeout(syncTimer);
    if (leaseExpiryTimer) clearTimeout(leaseExpiryTimer);

    if (engine?.activeInterval && engine.lastSample?.wall) {
      engine.stop(engine.lastSample.wall, reason);
    }
    if (engine) {
      engine.eligibility = null;
      engine.lastSample = null;
    }

    if (clearSession && credentials) {
      credentials.employeeId = null;
      credentials.systemAccessSessionId = null;
      credentials.sessionRef = null;
      credentials.offlineAuthorization = null;
      try { saveCredentials(); } catch {}
    }

    try { await flushPending({ maxBatches: 1, timeoutMs: 8000 }); } catch {}
    if (shouldContinueForNewSession(closingGeneration, sessionGeneration, Number.isInteger(credentials?.systemAccessSessionId))) {
      shutdownPromise = undefined;
      scheduleSync();
      scheduleHeartbeat(0);
      return;
    }
    if (store && store.pendingBatches(MAX_LEASE_BATCH_SIZE).length > 0) {
      lastMessage = 'Some activity remains safely stored on this computer and will retry after the next authorized session.';
    }
    try { store?.close(); } catch {}
    store = undefined;
    if (trayRef) {
      trayRef.destroy();
      trayRef = undefined;
    }
    allowQuit = true;
    app.quit();
  })();

  return shutdownPromise;
}

function clearLocalAuthorization() {
  engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  credentials = null;
  credentialStore.clear();
  lastMessage = 'Desktop credentials were cleared. Local activity history is preserved.';
  publish();
}

function clearBoundSession() {
  engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  if (!credentials) return;
  credentials.employeeId = null;
  credentials.systemAccessSessionId = null;
  credentials.sessionRef = null;
  credentials.offlineAuthorization = null;
  saveCredentials();
}

function scheduleLeaseExpiry(lease) {
  if (leaseExpiryTimer) clearTimeout(leaseExpiryTimer);
  const expiresAt = Date.parse(lease?.expires_at_utc ?? '');
  if (!Number.isFinite(expiresAt)) return;
  const leaseId = lease.lease_id;
  leaseExpiryTimer = setTimeout(() => {
    if (credentials?.offlineAuthorization?.lease_id !== leaseId || Date.now() < expiresAt) return;
    engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
    if (credentials) credentials.offlineAuthorization = null;
    saveCredentials();
    lastMessage = 'The bounded offline authorization expired. Local records remain saved for later synchronization.';
    publish();
    void requestQuit('offline_authorization_expired');
  }, Math.max(0, expiresAt - Date.now() + 25));
}

async function handleDeepLink(url) {
  const intent = parseDeepLink(url);
  if (!intent || !sessionLifecycle) return;
  showWindow();
  try {
    const result = await sessionLifecycle.handle(url);
    if (result.status === 'started') {
      networkState = 'online';
      lastMessage = 'Browser session linked. Collection still requires current server-authorized System Work.';
      publish();
      try {
        await heartbeatNow();
        heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
        scheduleHeartbeat(Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 60) * 1000);
      } catch {
        heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        scheduleHeartbeat(jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS));
      }
      return;
    }
    if (result.status === 'not_paired') lastMessage = 'Pair this desktop with the HRMS before opening a browser session.';
    else if (result.status === 'session_mismatch') lastMessage = 'The logout link belongs to a different browser session; current tracking was left unchanged.';
    else if (result.status === 'ended') lastMessage = 'Browser session ended. Pending local activity will be retained if synchronization is unavailable.';
    else if (result.status === 'duplicate') lastMessage = 'This session handoff was already processed.';
    else lastMessage = 'The desktop handoff was not accepted. Sign in again to create a fresh link.';
    publish();
  } catch {
    lastMessage = 'The desktop session could not be linked. Sign in again when the HRMS is available.';
    publish();
  }
}

function normalizeServerState(state) {
  if (state === 'active') return 'system_active';
  if (state === 'idle') return 'system_idle';
  return 'unknown';
}

async function flushPending({ maxBatches = MAX_BATCHES_PER_SYNC, timeoutMs = 15000 } = {}) {
  if (!credentials?.accessToken) return 0;
  if (syncInFlight) return syncInFlight;
  syncInFlight = (async () => {
    let acknowledged = 0;
    const batches = store.pendingBatches(MAX_LEASE_BATCH_SIZE).slice(0, maxBatches);
    for (const [index, rows] of batches.entries()) {
      if (index > 0) await new Promise((resolve) => setTimeout(resolve, 2200));
      const lease = JSON.parse(rows[0].offline_lease_json);
      const result = await api().syncBatch(credentials.accessToken, {
        attendance_session_id: Number(rows[0].server_session_id),
        offline_lease: lease,
        intervals: rows.map((row) => ({
          client_event_uuid: row.sync_id,
          activity_state: row.state === 'idle' ? 'system_idle' : 'system_active',
          connection_state: row.connectivity_state,
          started_at_utc: utcMicros(row.started_at_utc),
          ended_at_utc: utcMicros(row.ended_at_utc),
        })),
      }, timeoutMs);
      const confirmed = new Set([
        ...(Array.isArray(result?.accepted_event_uuids) ? result.accepted_event_uuids : []),
        ...(Array.isArray(result?.duplicate_event_uuids) ? result.duplicate_event_uuids : []),
      ]);
      const known = rows.filter((row) => confirmed.has(row.sync_id)).map((row) => row.sync_id);
      acknowledged += store.markSynced(known);
      if (known.length !== rows.length) break;
    }
    return acknowledged;
  })();
  try { return await syncInFlight; } finally { syncInFlight = undefined; }
}

async function rotateIfRequired() {
  const expiresAt = Date.parse(credentials?.credentialExpiresAtUtc ?? '');
  if (!Number.isFinite(expiresAt) || expiresAt - Date.now() > 7 * 24 * 60 * 60 * 1000) return;
  if (!credentialStore.available()) throw new Error('Operating-system credential encryption is unavailable.');
  const rotated = await api().rotate(credentials.accessToken);
  if (typeof rotated?.access_token !== 'string' || typeof rotated?.expires_at_utc !== 'string') {
    throw new Error('The server did not return a valid rotated credential.');
  }
  credentials.accessToken = rotated.access_token;
  credentials.credentialExpiresAtUtc = rotated.expires_at_utc;
  saveCredentials();
}

async function heartbeatNow() {
  if (heartbeatInFlight || !credentials?.accessToken || !Number.isInteger(credentials.systemAccessSessionId)) return;
  heartbeatInFlight = true;
  try {
    const activityState = engine.activeInterval?.state ?? 'unknown';
    engine.checkpoint('heartbeat_checkpoint');
    await flushPending();
    await rotateIfRequired();
    const response = await api().heartbeat(
      credentials.accessToken,
      normalizeServerState(activityState),
      new Date().toISOString(),
      credentials.systemAccessSessionId,
    );
    networkState = response?.connection_state === 'online' ? 'online' : 'unknown';
    if (response?.browser_session_active === false) {
      clearBoundSession();
      lastMessage = 'The browser session ended or expired. Collection stopped; local records are preserved.';
      publish();
      await requestQuit('browser_session_expired', { clearSession: true });
      return;
    }
    if (response?.authorized_for_collection === true && response.offline_authorization) {
      engine.checkpoint('authorization_renewal_checkpoint');
      applyLease(response.offline_authorization);
      heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
      lastMessage = 'Connected to the HRMS. Collection is limited to server-authorized System Work.';
      resetSampler();
    } else {
      engine.setEligibility({ authorized: false, connected: true, workMode: response?.work_state ?? 'unknown' });
      if (credentials.offlineAuthorization) {
        credentials.offlineAuthorization = null;
        saveCredentials();
      }
      lastMessage = response?.work_state === 'break'
        ? 'Collection is paused during the recorded break.'
        : 'The server has not authorized System Work collection.';
    }
    publish();
  } catch (error) {
    networkState = 'offline';
    lastMessage = 'HRMS connection unavailable. Any collection stops when the signed offline authorization expires.';
    if (error?.status === 401 || error?.status === 403) {
      clearLocalAuthorization();
      void requestQuit('desktop_authorization_revoked', { clearSession: true });
    }
    publish();
    throw error;
  } finally {
    heartbeatInFlight = false;
  }
}

function scheduleHeartbeat(delayMs = 0) {
  if (heartbeatTimer) clearTimeout(heartbeatTimer);
  heartbeatTimer = setTimeout(async () => {
    try {
      await heartbeatNow();
      heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
      if (credentials?.systemAccessSessionId) scheduleHeartbeat(Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 60) * 1000);
    } catch {
      if (credentials?.systemAccessSessionId) {
        const delay = jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        scheduleHeartbeat(delay);
      }
    }
  }, delayMs);
}

function scheduleSync(delayMs = INITIAL_SYNC_RETRY_MS) {
  if (syncTimer) clearTimeout(syncTimer);
  syncTimer = setTimeout(async () => {
    try {
      if (credentials?.accessToken) await flushPending();
      syncRetryCapMs = INITIAL_SYNC_RETRY_MS;
      publish();
      scheduleSync(INITIAL_SYNC_RETRY_MS);
    } catch (error) {
      if (error?.status === 401 || error?.status === 403) {
        clearLocalAuthorization();
        void requestQuit('desktop_authorization_revoked', { clearSession: true });
        return;
      }
      networkState = 'offline';
      const delay = jitteredBackoff(syncRetryCapMs, INITIAL_SYNC_RETRY_MS, MAX_SYNC_RETRY_MS);
      syncRetryCapMs = nextBackoffCap(syncRetryCapMs, INITIAL_SYNC_RETRY_MS, MAX_SYNC_RETRY_MS);
      publish();
      scheduleSync(delay);
    }
  }, delayMs);
}

function registerIpc() {
  ipcMain.handle('desktop:get-status', (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    return snapshot();
  });
  ipcMain.handle('desktop:pair', async (event, pairingCode) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (credentials?.accessToken) throw new Error('This desktop is already paired. Revoke it before pairing another account.');
    if (!credentialStore.available()) throw new Error('Operating-system credential encryption is unavailable.');
    if (typeof pairingCode !== 'string' || !/^[a-f0-9]{64}$/i.test(pairingCode.trim())) {
      throw new Error('Enter the complete single-use pairing code from the HRMS.');
    }
    const result = await api().consumeEnrollment(pairingCode.trim(), deviceUuid);
    if (typeof result?.access_token !== 'string' || !Number.isInteger(Number(result?.device_id))) {
      throw new Error('The server did not return a valid desktop credential.');
    }
    credentials = {
      version: 1,
      deviceId: Number(result.device_id),
      accessToken: result.access_token,
      credentialExpiresAtUtc: result.expires_at_utc,
      clientDeviceUuid: deviceUuid,
      offlineAuthorization: null,
    };
    try { saveCredentials(); } catch (error) { credentials = null; throw error; }
    networkState = 'online';
    lastMessage = 'Desktop paired. Waiting for server-authorized System Work.';
    publish();
    if (Number.isInteger(credentials.systemAccessSessionId)) {
      try {
        await heartbeatNow();
        heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
        scheduleHeartbeat(Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 60) * 1000);
      } catch {
        const delay = jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
        scheduleHeartbeat(delay);
      }
    }
    return snapshot();
  });
  ipcMain.handle('desktop:revoke', async (event) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    if (!credentials?.accessToken) return snapshot();
    try {
      engine.checkpoint('employee_revoked_tracking');
      await flushPending();
      await api().revoke(credentials.accessToken);
      clearLocalAuthorization();
      return snapshot();
    } catch (error) {
      if (error?.status === 401 || error?.status === 403) clearLocalAuthorization();
      throw new Error('The device could not be revoked right now. Local activity remains preserved.');
    }
  });
  ipcMain.handle('desktop:set-paused', (event, paused) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    collectionPaused = paused === true;
    if (collectionPaused) engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
    else scheduleHeartbeat(0);
    lastMessage = collectionPaused ? 'Collection paused by the employee.' : 'Checking current server authorization.';
    publish();
    return snapshot();
  });
  ipcMain.handle('desktop:set-settings', (event, settings) => {
    if (!isTrustedRenderer(event)) throw new Error('Untrusted renderer.');
    const threshold = Number(settings?.idleThresholdSeconds);
    const sampleInterval = Number(settings?.sampleIntervalSeconds);
    if (!Number.isInteger(threshold) || threshold < 60 || threshold > 7200
      || !Number.isInteger(sampleInterval) || sampleInterval < 2 || sampleInterval > 60) {
      throw new Error('Choose an idle threshold from 60 to 7200 seconds and a sample interval from 2 to 60 seconds.');
    }
    idleThresholdSeconds = threshold;
    sampleIntervalSeconds = sampleInterval;
    fs.writeFileSync(settingsPath, JSON.stringify({ idleThresholdSeconds, sampleIntervalSeconds }), { mode: 0o600 });
    resetSampler();
    return snapshot();
  });
  ipcMain.on('desktop:subscribe', (event) => {
    if (isTrustedRenderer(event)) publish();
  });
}

if (protocolRegistration.primary) {
  app.whenReady().then(() => {
    enableWindowsSignInStartup(app);
    const userData = app.getPath('userData');
    store = new ActivityStore(path.join(userData, 'work-mode-activity.sqlite'));
    credentialStore = new CredentialStore({ safeStorage, filePath: path.join(userData, 'desktop-credentials.bin') });
    deviceUuid = loadOrCreateDeviceUuid(path.join(userData, 'client-device-id.txt'));
    settingsPath = path.join(userData, 'desktop-settings.json');
    try {
      const settings = JSON.parse(fs.readFileSync(settingsPath, 'utf8'));
      if (Number.isInteger(settings.idleThresholdSeconds) && settings.idleThresholdSeconds >= 60 && settings.idleThresholdSeconds <= 7200) idleThresholdSeconds = settings.idleThresholdSeconds;
      if (Number.isInteger(settings.sampleIntervalSeconds) && settings.sampleIntervalSeconds >= 2 && settings.sampleIntervalSeconds <= 60) sampleIntervalSeconds = settings.sampleIntervalSeconds;
    } catch {}
    engine = new ActivityEngine({
      store,
      connectivityState: () => networkState === 'online' ? 'connected' : networkState,
    });
    credentials = credentialStore.load();
    try { if (credentials?.accessToken) api(); } catch { lastMessage = 'Configure the trusted HRMS HTTPS origin before connecting.'; }
    sessionLifecycle = new DesktopSessionLifecycle({
      api: { consumeSessionHandoff: (accessToken, code) => api().consumeSessionHandoff(accessToken, code) },
      getCredentials: () => credentials,
      setCredentials: (value) => { credentials = value; },
      saveCredentials,
      engine,
      onSessionStarted: () => { sessionGeneration += 1; },
      onSessionEnded: () => requestQuit('browser_logout', { clearSession: true }),
    });
    registerIpc();
    buildTray();
    buildWindow();
    powerMonitor.on('lock-screen', () => { engine.setScreenLocked(true); publish(); });
    powerMonitor.on('unlock-screen', () => { engine.setScreenLocked(false); engine.resume(); sample(); });
    powerMonitor.on('suspend', () => { engine.suspend(); publish(); });
    powerMonitor.on('resume', () => { engine.resume(); sample(); });
    resetSampler();
    scheduleSync();
    app.on('activate', showWindow);
    const initialLinks = pendingDeepLinks.splice(0);
    for (const link of initialLinks) queueDeepLink(link);
    if (initialLinks.length === 0 && credentials?.accessToken && Number.isInteger(credentials.systemAccessSessionId)) {
      void restoreSessionAuthorization();
    }
  });

  app.on('before-quit', (event) => {
    if (allowQuit) return;
    event.preventDefault();
    void requestQuit('application_exit');
  });

  app.on('window-all-closed', () => {});
}

async function restoreSessionAuthorization() {
  try {
    await heartbeatNow();
    heartbeatRetryCapMs = INITIAL_HEARTBEAT_RETRY_MS;
    if (credentials?.systemAccessSessionId) scheduleHeartbeat(Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 60) * 1000);
  } catch (error) {
    if (error?.status === 401 || error?.status === 403 || !credentials?.systemAccessSessionId) return;

    if (applyStoredLease()) {
      lastMessage = 'The HRMS is unavailable. The prior server-signed work authorization remains valid for a limited time.';
    } else {
      engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
      lastMessage = 'The HRMS is unavailable. Activity collection is paused until authorization can be checked.';
    }
    const delay = jitteredBackoff(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
    heartbeatRetryCapMs = nextBackoffCap(heartbeatRetryCapMs, INITIAL_HEARTBEAT_RETRY_MS, MAX_HEARTBEAT_RETRY_MS);
    scheduleHeartbeat(delay);
    publish();
  }
}
