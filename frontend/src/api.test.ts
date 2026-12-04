import { afterEach, describe, expect, it, vi } from 'vitest';
import { activateInvitation, ApiError, api, currentUser, resetPassword, safeDesktopLaunchUrl, safeDesktopShutdownUrl, signIn, switchWorkspace, verifyMfa } from './api';

afterEach(() => vi.unstubAllGlobals());

describe('central API client', () => {
  it('rejects non-local request targets', async () => {
    vi.stubGlobal('document', { cookie: '' });
    await expect(api('//external.example')).rejects.toThrow('Invalid API path.');
  });

  it('uses session cookies and CSRF protection for workspace changes', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=encoded-token' });
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { active_workspace: { id: 4, name: 'HR', permissions: [] } } }) });
    vi.stubGlobal('fetch', fetchMock);
    await switchWorkspace(4);
    expect(fetchMock).toHaveBeenCalledWith('/api/v1/me/workspace', expect.objectContaining({
      method: 'PUT', credentials: 'same-origin', body: '{"workspace_id":4}',
      headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'encoded-token' }),
    }));
  });

  it('does not convert authorization failure into user data', async () => {
    vi.stubGlobal('document', { cookie: '' });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 403, json: async () => ({ message: 'Forbidden' }) }));
    await expect(currentUser()).rejects.toBeInstanceOf(ApiError);
  });

  it('uses existing Fortify login and Sanctum CSRF contracts for an employee identifier', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Authenticated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await signIn('EMP-1042', 'temporary secret', { latitude: 12, longitude: 77, accuracy_meters: 8, captured_at: '2026-12-04T10:00:00.000Z' });
    expect(fetchMock.mock.calls.map(([path]) => path)).toEqual(['/sanctum/csrf-cookie', '/login']);
    expect(fetchMock.mock.calls[1][1]).toMatchObject({
      method: 'POST', credentials: 'same-origin', body: JSON.stringify({
        email: 'EMP-1042', password: 'temporary secret',
        location: { latitude: 12, longitude: 77, accuracy_meters: 8, captured_at: '2026-12-04T10:00:00.000Z' },
      }), headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    });
  });

  it('supports the backend MFA recovery-code contract without storing the challenge', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Authenticated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await verifyMfa('a'.repeat(64), { recovery_code: 'one-time-code' });
    expect(fetchMock.mock.calls[1]).toMatchObject(['/two-factor-challenge', expect.objectContaining({
      method: 'POST', body: JSON.stringify({ challenge_id: 'a'.repeat(64), recovery_code: 'one-time-code' }),
    })]);
  });

  it('posts invitation activation through the existing API and protects the request with CSRF', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Account activated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await activateInvitation('single-use-token', 'StrongPassword!123', 'StrongPassword!123');
    expect(fetchMock.mock.calls[1]).toMatchObject(['/api/v1/invitations/activate', expect.objectContaining({
      method: 'POST', credentials: 'same-origin',
      body: JSON.stringify({ token: 'single-use-token', password: 'StrongPassword!123', password_confirmation: 'StrongPassword!123' }),
      headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    })]);
  });

  it('posts password recovery using the existing reset contract and session cookies', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=csrf-value' });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({}) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Password updated.' }) });
    vi.stubGlobal('fetch', fetchMock);
    await resetPassword('employee@example.test', 'opaque-token', 'StrongPassword!123', 'StrongPassword!123');
    expect(fetchMock.mock.calls[1]).toMatchObject(['/reset-password', expect.objectContaining({
      method: 'POST', body: JSON.stringify({
        email: 'employee@example.test', token: 'opaque-token', password: 'StrongPassword!123', password_confirmation: 'StrongPassword!123',
      }), headers: expect.objectContaining({ 'X-XSRF-TOKEN': 'csrf-value' }),
    })]);
  });

  it('accepts only backend-shaped one-time desktop protocol URLs', () => {
    expect(safeDesktopLaunchUrl(`eevworkforce://session/start?handoff=${'a'.repeat(64)}`)).toContain('eevworkforce://session/start?handoff=');
    expect(safeDesktopLaunchUrl('https://attacker.invalid/session/start?handoff=token')).toBeNull();
    expect(safeDesktopLaunchUrl(`eevworkforce://session/start?handoff=${'a'.repeat(64)}&next=https://attacker.invalid`)).toBeNull();
    expect(safeDesktopShutdownUrl(`eevworkforce://session/end?session_ref=${'b'.repeat(64)}`)).toContain('eevworkforce://session/end?session_ref=');
    expect(safeDesktopShutdownUrl(`eevworkforce://session/start?handoff=${'b'.repeat(64)}`)).toBeNull();
  });
});
