const assert = require('node:assert/strict');
const test = require('node:test');
const { enableWindowsSignInStartup } = require('../src/windows-startup.cjs');

test('packaged Windows companion configures visible sign-in startup', () => {
  const calls = [];
  const app = { isPackaged: true, setLoginItemSettings: (settings) => calls.push(settings) };
  assert.equal(enableWindowsSignInStartup(app, { platform: 'win32', executablePath: 'C:\\EEV\\companion.exe' }), true);
  assert.deepEqual(calls, [{ openAtLogin: true, path: 'C:\\EEV\\companion.exe' }]);
});

test('development, other operating systems and unsupported runtimes do not change startup settings', () => {
  const calls = [];
  const app = { isPackaged: false, setLoginItemSettings: (settings) => calls.push(settings) };
  assert.equal(enableWindowsSignInStartup(app, { platform: 'win32' }), false);
  assert.equal(enableWindowsSignInStartup(app, { platform: 'darwin', isPackaged: true }), false);
  assert.equal(enableWindowsSignInStartup({}, { platform: 'win32', isPackaged: true }), false);
  assert.deepEqual(calls, []);
});
