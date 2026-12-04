import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, api, currentUser, switchWorkspace } from './api';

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
});
