const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const test = require('node:test');
const { findDeepLink, parseDeepLink, registerProtocolHandling } = require('../src/deep-link.cjs');

const handoff = 'a'.repeat(64);
const sessionRef = 'b'.repeat(64);
const pairingCode = 'c'.repeat(64);
const deviceUuid = '2f01ed5d-83b0-4d97-9ecf-60afcc6be6da';

test('deep-link parser accepts only the exact start and matching-session end contracts', () => {
  assert.deepEqual(parseDeepLink(`eevworkforce://session/start?handoff=${handoff}`), {
    type: 'start', handoffCode: handoff,
  });
  assert.deepEqual(parseDeepLink(`eevworkforce://session/end?session_ref=${sessionRef}`), {
    type: 'end', sessionRef,
  });
  assert.equal(findDeepLink(['electron.exe', `eevworkforce://session/start?handoff=${handoff}`]), `eevworkforce://session/start?handoff=${handoff}`);
});

test('deep-link parser accepts only a single-use device enrollment with a version 4 UUID', () => {
  assert.deepEqual(parseDeepLink(`eevworkforce://device/pair?pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}`), {
    type: 'pair', pairingCode, clientDeviceUuid: deviceUuid,
  });
  for (const value of [
    `eevworkforce://device/pair?pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}&extra=1`,
    `eevworkforce://device/pair?pairing_code=${pairingCode}&pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}`,
    `eevworkforce://device/pair?pairing_code=${pairingCode}&client_device_uuid=not-a-uuid`,
    `eevworkforce://device/pair?pairing_code=${'d'.repeat(63)}&client_device_uuid=${deviceUuid}`,
    `eevworkforce://user:pass@device/pair?pairing_code=${pairingCode}&client_device_uuid=${deviceUuid}`,
  ]) assert.equal(parseDeepLink(value), null);
});

test('deep-link parser rejects URL credentials, wrong destinations, extra and duplicate query parameters', () => {
  for (const value of [
    `other://session/start?handoff=${handoff}`,
    `eevworkforce://attacker/start?handoff=${handoff}`,
    `eevworkforce://session.evil/start?handoff=${handoff}`,
    `eevworkforce://user:pass@session/start?handoff=${handoff}`,
    `eevworkforce://session/start?handoff=${handoff}&extra=1`,
    `eevworkforce://session/start?handoff=${handoff}&handoff=${handoff}`,
    `eevworkforce://session/end?session_ref=${sessionRef}&session_ref=${sessionRef}`,
    `eevworkforce://session/start?handoff=${'c'.repeat(63)}`,
    `eevworkforce://session/stop?session_ref=${sessionRef}`,
  ]) assert.equal(parseDeepLink(value), null);
});

test('protocol registration acquires one app instance and routes only validated links', () => {
  class MockApp extends EventEmitter {
    requestSingleInstanceLock() { return true; }
    setAsDefaultProtocolClient(...args) { this.protocolArgs = args; }
  }
  const app = new MockApp();
  const received = [];
  let activated = 0;
  const result = registerProtocolHandling(app, {
    argv: ['electron.exe', 'app.js', `eevworkforce://session/start?handoff=${handoff}`],
    defaultApp: true,
    executablePath: 'electron.exe',
    entryPath: 'app.js',
    onDeepLink: (link) => received.push(link),
    onActivate: () => { activated += 1; },
  });
  assert.equal(result.primary, true);
  assert.equal(result.initialLink, `eevworkforce://session/start?handoff=${handoff}`);
  assert.equal(app.protocolArgs[0], 'eevworkforce');
  app.emit('second-instance', {}, ['electron.exe', `eevworkforce://session/end?session_ref=${sessionRef}`], '.');
  assert.equal(activated, 1);
  assert.deepEqual(received, [`eevworkforce://session/end?session_ref=${sessionRef}`]);
  const event = { preventDefault() { this.defaultPrevented = true; } };
  app.emit('open-url', event, `eevworkforce://session/end?session_ref=${sessionRef}`);
  assert.equal(event.defaultPrevented, true);
  assert.equal(received.length, 2);
});

test('a second process cannot become an independent companion instance', () => {
  const app = new EventEmitter();
  app.requestSingleInstanceLock = () => false;
  app.setAsDefaultProtocolClient = () => assert.fail('A losing process must not register itself.');
  const result = registerProtocolHandling(app, { argv: ['electron.exe'] });
  assert.deepEqual(result, { primary: false, initialLink: null });
  assert.equal(app.listenerCount('second-instance'), 0);
});
