const PROTOCOL = 'eevworkforce';

function parseDeepLink(value) {
  if (typeof value !== 'string' || value.length > 256) return null;

  let url;
  try { url = new URL(value); } catch { return null; }
  if (url.protocol !== `${PROTOCOL}:` || url.hostname !== 'session'
    || url.username || url.password || url.port || url.hash) return null;

  const keys = [...url.searchParams.keys()];
  if (url.pathname === '/start' && keys.length === 1 && keys[0] === 'handoff') {
    const values = url.searchParams.getAll('handoff');
    if (values.length !== 1 || !/^[a-f0-9]{64}$/i.test(values[0])) return null;
    return { type: 'start', handoffCode: values[0].toLowerCase() };
  }
  if (url.pathname === '/end' && keys.length === 1 && keys[0] === 'session_ref') {
    const values = url.searchParams.getAll('session_ref');
    if (values.length !== 1 || !/^[a-f0-9]{64}$/i.test(values[0])) return null;
    return { type: 'end', sessionRef: values[0].toLowerCase() };
  }

  return null;
}

function findDeepLink(argumentsList) {
  if (!Array.isArray(argumentsList)) return null;
  for (const argument of argumentsList) {
    if (typeof argument === 'string' && parseDeepLink(argument)) return argument;
  }
  return null;
}

function registerProtocolHandling(app, {
  argv = process.argv,
  defaultApp = process.defaultApp,
  executablePath = process.execPath,
  entryPath = process.argv[1],
  onDeepLink = () => {},
  onActivate = () => {},
} = {}) {
  const primary = app.requestSingleInstanceLock();
  if (!primary) return { primary: false, initialLink: null };

  if (defaultApp && entryPath) {
    app.setAsDefaultProtocolClient(PROTOCOL, executablePath, [require('node:path').resolve(entryPath)]);
  } else {
    app.setAsDefaultProtocolClient(PROTOCOL);
  }

  app.on('second-instance', (_event, commandLine) => {
    onActivate();
    const link = findDeepLink(commandLine);
    if (link) onDeepLink(link);
  });
  app.on('open-url', (event, url) => {
    event.preventDefault();
    if (parseDeepLink(url)) onDeepLink(url);
  });

  return { primary: true, initialLink: findDeepLink(argv) };
}

module.exports = { PROTOCOL, findDeepLink, parseDeepLink, registerProtocolHandling };
