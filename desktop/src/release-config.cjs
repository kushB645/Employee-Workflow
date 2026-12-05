const path = require('node:path');

const packageJson = require('../package.json');

function httpsUrl(value, label, originOnly = false) {
  if (typeof value !== 'string' || value.trim() === '') throw new Error(`${label} is required for a Windows release build.`);
  let parsed;
  try { parsed = new URL(value); } catch { throw new Error(`${label} must be an HTTPS origin.`); }
  if (parsed.protocol !== 'https:' || !parsed.hostname || parsed.username || parsed.password
    || parsed.search || parsed.hash || (originOnly && !['', '/'].includes(parsed.pathname))) {
    throw new Error(`${label} must be an HTTPS ${originOnly ? 'origin without credentials, paths, queries or fragments' : 'URL without credentials, queries or fragments'}.`);
  }
  const pathSuffix = originOnly || parsed.pathname === '/' ? '' : `/${parsed.pathname.replace(/^\/+|\/+$/g, '')}`;
  return `${parsed.origin}${pathSuffix}${originOnly || pathSuffix === '' ? '' : '/'}`;
}

function createWindowsBuildConfiguration(env = process.env) {
  const apiOrigin = httpsUrl(env.EEV_API_BASE_URL, 'EEV_API_BASE_URL', true);
  const updateUrl = httpsUrl(env.EEV_DESKTOP_UPDATE_URL, 'EEV_DESKTOP_UPDATE_URL');
  const publisherName = typeof env.EEV_DESKTOP_PUBLISHER_NAME === 'string' ? env.EEV_DESKTOP_PUBLISHER_NAME.trim() : '';
  if (!publisherName || publisherName.length > 256) throw new Error('EEV_DESKTOP_PUBLISHER_NAME must match the Windows code-signing certificate subject.');
  if (!(env.CSC_LINK || env.CSC_NAME)) throw new Error('A trusted Windows signing certificate is required; unsigned release installers are blocked.');

  const productName = 'EEV Workforce';
  return {
    ...packageJson.build,
    appId: 'com.eev.workforce.companion',
    productName,
    artifactName: `${productName} Setup.` + '${ext}',
    extraMetadata: { eevApiBaseUrl: apiOrigin },
    directories: { output: path.join(__dirname, '..', 'dist') },
    win: {
      ...packageJson.build.win,
      publisherName,
      verifyUpdateCodeSignature: true,
      target: [{ target: 'nsis', arch: ['x64'] }],
    },
    nsis: {
      ...packageJson.build.nsis,
      oneClick: false,
      perMachine: false,
      allowElevation: false,
      createDesktopShortcut: true,
      createStartMenuShortcut: true,
    },
    publish: [{ provider: 'generic', url: updateUrl, channel: 'latest' }],
  };
}

function validateWindowsBuild(env = process.env) {
  createWindowsBuildConfiguration(env);
  return true;
}

if (require.main === module && process.argv.includes('--check')) {
  try {
    validateWindowsBuild();
    process.stdout.write('Release configuration verified.\n');
  } catch (error) {
    process.stderr.write(`${error.message}\n`);
    process.exitCode = 1;
  }
}

module.exports = { createWindowsBuildConfiguration, validateWindowsBuild };
