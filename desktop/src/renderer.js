const pairingSection = document.querySelector('#pairing');
const deviceControls = document.querySelector('#device-controls');
const pairingInput = document.querySelector('#pairing-code');
const errorBox = document.querySelector('#error');
let currentStatus;

function render(status) {
  currentStatus = status;
  document.querySelector('#status-heading').textContent = status.tracking
    ? (status.state === 'idle' ? 'Authorized: no recent input' : 'Authorized: recent input observed')
    : status.paired ? status.sessionBound ? 'Browser session linked; collection paused' : 'Paired; awaiting browser sign-in' : 'Not paired';
  document.querySelector('#status-detail').textContent = status.tracking
    ? `Connection ${status.networkState}; server authorization expires ${status.authorizedUntilUtc ?? 'soon'}.`
    : status.suspended ? 'System is suspended; activity is not classified.'
      : status.screenLocked ? 'Screen is locked; activity is not classified.'
      : status.paired ? status.sessionBound ? 'No active server-authorized System Work collection is running.' : 'Sign in through the HRMS to link this desktop session.'
          : 'Pair this device with your existing HRMS account.';
  document.querySelector('#status-message').textContent = status.lastMessage ?? '';
  document.querySelector('#device-uuid').textContent = status.deviceUuid ?? 'Unavailable';
  document.querySelector('#paired-device-id').textContent = status.deviceId ?? '';
  document.querySelector('#idle-threshold').value = status.idleThresholdSeconds;
  document.querySelector('#sample-interval').value = status.sampleIntervalSeconds;
  document.querySelector('#encryption-warning').hidden = status.credentialEncryptionAvailable;
  pairingSection.hidden = status.paired;
  deviceControls.hidden = !status.paired;
  document.querySelector('#pair-device').disabled = !status.credentialEncryptionAvailable;
  document.querySelector('#pause-collection').textContent = status.collectionPaused ? 'Resume collection' : 'Pause collection';
  const pill = document.querySelector('#state-pill');
  pill.textContent = status.suspended ? 'System unavailable'
    : status.screenLocked ? 'Screen locked'
      : status.tracking ? status.state === 'idle' ? 'No input observed' : 'Input observed'
        : status.networkState === 'offline' ? 'Offline / bounded' : 'Paused';
  pill.className = status.tracking ? 'pill active' : 'pill';

  const tbody = document.querySelector('#intervals');
  tbody.replaceChildren();
  if (status.recentIntervals.length === 0) {
    const row = tbody.insertRow();
    const cell = row.insertCell(); cell.colSpan = 4; cell.textContent = 'No local intervals recorded.';
    return;
  }
  for (const item of status.recentIntervals) {
    const row = tbody.insertRow();
    const state = item.state === 'active' ? 'Input observed' : 'No input observed';
    const duration = item.duration_seconds === null ? 'In progress' : `${item.duration_seconds} sec`;
    for (const value of [state, item.started_at_utc, duration, item.sync_state === 'synced' ? 'Acknowledged' : 'Pending']) {
      row.insertCell().textContent = String(value);
    }
  }
}

async function run(action) {
  errorBox.hidden = true;
  try { render(await action()); }
  catch (error) {
    errorBox.textContent = error instanceof Error ? error.message : 'Action failed.';
    errorBox.hidden = false;
  }
}

document.querySelector('#pair-device').addEventListener('click', async () => {
  const code = pairingInput.value.trim();
  pairingInput.value = '';
  await run(() => window.workModeDesktop.pair(code));
});
document.querySelector('#pause-collection').addEventListener('click', () => run(() => window.workModeDesktop.setPaused(!currentStatus?.collectionPaused)));
document.querySelector('#revoke-device').addEventListener('click', () => {
  if (window.confirm('Revoke this desktop credential? Local history will be preserved.')) run(() => window.workModeDesktop.revoke());
});
document.querySelector('#save-settings').addEventListener('click', () => run(() => window.workModeDesktop.setSettings({
  idleThresholdSeconds: document.querySelector('#idle-threshold').value,
  sampleIntervalSeconds: document.querySelector('#sample-interval').value,
})));
window.workModeDesktop.subscribe(render);
window.workModeDesktop.getStatus().then(render).catch(() => {});
