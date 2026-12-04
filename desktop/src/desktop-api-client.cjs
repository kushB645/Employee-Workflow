class DesktopApiClient {
  constructor(baseUrl, { fetchImpl = globalThis.fetch } = {}) {
    let parsed;
    try { parsed = new URL(baseUrl); } catch { throw new Error('Configure a valid HTTPS HRMS API origin.'); }
    if (parsed.protocol !== 'https:' || !parsed.hostname || parsed.username || parsed.password
      || parsed.search || parsed.hash || !['', '/'].includes(parsed.pathname)) {
      throw new Error('The HRMS API must use a trusted HTTPS origin without embedded credentials or paths.');
    }
    if (typeof fetchImpl !== 'function') throw new Error('A secure HTTP client is unavailable.');
    this.origin = parsed.origin;
    this.fetch = fetchImpl;
  }

  consumeEnrollment(pairingCode, clientDeviceUuid) {
    return this.request('/api/v1/desktop/enrollments/consume', {
      method: 'POST',
      body: { pairing_code: pairingCode, client_device_uuid: clientDeviceUuid },
    });
  }

  consumeSessionHandoff(accessToken, handoffCode) {
    return this.request('/api/v1/desktop/session-handoffs/consume', {
      method: 'POST', accessToken, body: { handoff_code: handoffCode },
    });
  }

  heartbeat(accessToken, activityState, clientTimeUtc, systemAccessSessionId) {
    return this.request('/api/v1/desktop/heartbeat', {
      method: 'POST', accessToken, body: {
        activity_state: activityState,
        client_time_utc: clientTimeUtc,
        system_access_session_id: systemAccessSessionId,
      },
    });
  }

  syncBatch(accessToken, batch, timeoutMs = 15000) {
    return this.request('/api/v1/desktop/activity-batches', { method: 'POST', accessToken, body: batch, timeoutMs });
  }

  rotate(accessToken) {
    return this.request('/api/v1/desktop/device/credentials/rotate', { method: 'POST', accessToken });
  }

  revoke(accessToken) {
    return this.request('/api/v1/desktop/device/revoke', { method: 'POST', accessToken });
  }

  async request(path, { method, accessToken, body, timeoutMs = 15000 } = {}) {
    const response = await this.fetch(`${this.origin}${path}`, {
      method,
      redirect: 'error',
      signal: AbortSignal.timeout(Math.max(1000, Math.min(15000, Number(timeoutMs) || 15000))),
      headers: {
        Accept: 'application/json',
        'Cache-Control': 'no-store',
        Pragma: 'no-cache',
        ...(body ? { 'Content-Type': 'application/json' } : {}),
        ...(accessToken ? { Authorization: `Bearer ${accessToken}` } : {}),
      },
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    let payload = null;
    try { payload = await response.json(); } catch {}
    if (!response.ok) {
      const error = new Error(typeof payload?.message === 'string' ? payload.message : 'The HRMS request was rejected.');
      error.status = response.status;
      throw error;
    }
    return payload?.data ?? null;
  }
}

module.exports = { DesktopApiClient };
