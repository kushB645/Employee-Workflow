function classifyInactivity(idleSeconds, thresholdSeconds, { screenLocked = false, suspended = false } = {}) {
  if (screenLocked || suspended || !Number.isFinite(idleSeconds) || !Number.isInteger(thresholdSeconds)
    || thresholdSeconds < 1 || idleSeconds < 0) return 'unknown';
  return idleSeconds >= thresholdSeconds ? 'idle' : 'active';
}

module.exports = { classifyInactivity };
