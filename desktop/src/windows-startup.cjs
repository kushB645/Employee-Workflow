function enableWindowsSignInStartup(app, {
  platform = process.platform,
  isPackaged = app?.isPackaged === true,
  executablePath = process.execPath,
} = {}) {
  if (platform !== 'win32' || !isPackaged || typeof app?.setLoginItemSettings !== 'function') return false;

  app.setLoginItemSettings({ openAtLogin: true, path: executablePath });
  return true;
}

module.exports = { enableWindowsSignInStartup };
