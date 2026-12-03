const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { app, BrowserWindow, ipcMain, powerMonitor, safeStorage } = require('electron');
const { ActivityEngine } = require('./activity-engine.cjs');
const { ActivityStore } = require('./activity-store.cjs');
const { classifyInactivity } = require('./activity-classifier.cjs');
const { CredentialStore } = require('./credential-store.cjs');
const { DesktopApiClient } = require('./desktop-api-client.cjs');
const { loadOrCreateDeviceUuid } = require('./device-identity.cjs');

const OFFLINE_WINDOW_MS = 5 * 60 * 1000;
const MAX_LEASE_BATCH_SIZE = 50;
const MAX_BATCHES_PER_SYNC = 10;
let windowRef;
let store;
let engine;
let apiClient;
let credentialStore;
let credentials;
let deviceUuid;
let intervalTimer;
let heartbeatTimer;
let syncTimer;
let syncRetryDelay = 30000;
let heartbeatInFlight = false;
let syncInFlight;
let heartbeatRetryDelay = 5000;
let collectionPaused = false;
let networkState = 'offline';
let lastMessage = '';
let idleThresholdSeconds = 300;
let sampleIntervalSeconds = 5;
let settingsPath;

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
}

function saveCredentials() {
  if (credentials) credentialStore.save(credentials);
}

function validLease(lease, deviceId) {
  if (!lease || Number(lease.device_id) !== Number(deviceId)
    || !Number.isInteger(Number(lease.employee_id))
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
  if (!credentials || !validLease(lease, credentials.deviceId)) {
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
  windowRef.on('closed', () => { windowRef = undefined; });
  windowRef.loadFile(path.join(__dirname, 'index.html'));
}

function clearLocalAuthorization() {
  engine?.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
  credentials = null;
  credentialStore.clear();
  lastMessage = 'Desktop credentials were cleared. Local activity history is preserved.';
  publish();
}

function normalizeServerState(state) {
  if (state === 'active') return 'system_active';
  if (state === 'idle') return 'system_idle';
  return 'unknown';
}

async function flushPending() {
  if (!credentials?.accessToken) return 0;
  if (syncInFlight) return syncInFlight;
  syncInFlight = (async () => {
    let acknowledged = 0;
    const batches = store.pendingBatches(MAX_LEASE_BATCH_SIZE).slice(0, MAX_BATCHES_PER_SYNC);
    for (const [index, rows] of batches.entries()) {
      if (index > 0) await new Promise((resolve) => setTimeout(resolve, 2200));
      const lease = JSON.parse(rows[0].offline_lease_json);
      const result = await api().syncBatch(credentials.accessToken, {
        attendance_session_id: Number(rows[0].server_session_id),
        offline_lease: lease,
        intervals: rows.map((row) => ({
          client_event_uuid: row.sync_id,
          activity_state: row.state === 'idle' ? 'system_idle' : 'system_active',
          started_at_utc: utcMicros(row.started_at_utc),
          ended_at_utc: utcMicros(row.ended_at_utc),
        })),
      });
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
  if (heartbeatInFlight || !credentials?.accessToken) return;
  heartbeatInFlight = true;
  try {
    const activityState = engine.activeInterval?.state ?? 'unknown';
    engine.checkpoint('heartbeat_checkpoint');
    await flushPending();
    if (store.pendingBatches(MAX_LEASE_BATCH_SIZE).length > 0) {
      networkState = 'syncing';
      credentials.offlineAuthorization = null;
      saveCredentials();
      engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
      lastMessage = 'Previously recorded activity is still syncing. New work collection is paused until it is acknowledged.';
      publish();
      return;
    }
    await rotateIfRequired();
    const response = await api().heartbeat(credentials.accessToken, normalizeServerState(activityState), new Date().toISOString());
    networkState = response?.connection_state === 'online' ? 'online' : 'unknown';
    if (response?.authorized_for_collection === true && response.offline_authorization) {
      engine.checkpoint('authorization_renewal_checkpoint');
      await flushPending();
      if (store.pendingBatches(MAX_LEASE_BATCH_SIZE).length > 0) {
        credentials.offlineAuthorization = null;
        saveCredentials();
        engine.setEligibility({ authorized: false, connected: false, workMode: 'unknown' });
        lastMessage = 'Previously recorded activity is still syncing. New work collection remains paused.';
        publish();
        return;
      }
      applyLease(response.offline_authorization);
      heartbeatRetryDelay = 5000;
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
    if (error?.status === 401 || error?.status === 403) clearLocalAuthorization();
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
      scheduleHeartbeat(Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 60) * 1000);
    } catch {
      heartbeatRetryDelay = Math.min(120000, Math.max(5000, heartbeatRetryDelay * 2));
      scheduleHeartbeat(heartbeatRetryDelay);
    }
  }, delayMs);
}

function scheduleSync(delayMs = syncRetryDelay) {
  if (syncTimer) clearTimeout(syncTimer);
  syncTimer = setTimeout(async () => {
    try {
      if (credentials?.accessToken) await flushPending();
      syncRetryDelay = 30000;
      publish();
      scheduleSync(syncRetryDelay);
    } catch (error) {
      if (error?.status === 401 || error?.status === 403) clearLocalAuthorization();
      else networkState = 'offline';
      syncRetryDelay = Math.min(300000, Math.max(30000, syncRetryDelay * 2));
      publish();
      scheduleSync(syncRetryDelay);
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
    try {
      await heartbeatNow();
      scheduleHeartbeat(Number(process.env.EEV_DESKTOP_HEARTBEAT_SECONDS || 60) * 1000);
    } catch {
      scheduleHeartbeat(heartbeatRetryDelay);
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

app.whenReady().then(() => {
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
  engine = new ActivityEngine({ store });
  credentials = credentialStore.load();
  try { if (credentials?.accessToken) api(); } catch (error) { lastMessage = error.message; }
  registerIpc();
  buildWindow();
  powerMonitor.on('lock-screen', () => { engine.setScreenLocked(true); publish(); });
  powerMonitor.on('unlock-screen', () => { engine.setScreenLocked(false); engine.resume(); sample(); });
  powerMonitor.on('suspend', () => { engine.suspend(); publish(); });
  powerMonitor.on('resume', () => { engine.resume(); sample(); });
  applyStoredLease();
  resetSampler();
  if (credentials?.accessToken) scheduleHeartbeat(0);
  scheduleSync();
  app.on('activate', () => { if (BrowserWindow.getAllWindows().length === 0) buildWindow(); });
});

app.on('before-quit', () => {
  if (intervalTimer) clearInterval(intervalTimer);
  if (heartbeatTimer) clearTimeout(heartbeatTimer);
  if (syncTimer) clearTimeout(syncTimer);
  if (engine && engine.activeInterval) engine.stop(engine.lastSample?.wall ?? new Date(), 'app_closed');
  if (store) store.close();
});

app.on('window-all-closed', () => app.quit());
