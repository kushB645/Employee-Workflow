const crypto = require('node:crypto');
const fs = require('node:fs');

function loadOrCreateDeviceUuid(filePath, fsImpl = fs) {
  try {
    const value = fsImpl.readFileSync(filePath, 'utf8').trim();
    if (/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value)) return value;
  } catch {}
  const value = crypto.randomUUID();
  fsImpl.mkdirSync(require('node:path').dirname(filePath), { recursive: true });
  fsImpl.writeFileSync(filePath, `${value}\n`, { mode: 0o600 });
  return value;
}

module.exports = { loadOrCreateDeviceUuid };
