export type Workspace = { id: number; name: string; permissions: string[] };
export type CurrentUser = {
  id: number;
  name: string;
  email: string;
  workspaces: Workspace[];
  active_workspace: Workspace | null;
  employee: { id: number; employee_number: string; designation: string | null; department: string | null; office: string | null } | null;
};

export class ApiError extends Error {
  constructor(public status: number, message: string) { super(message); }
}

function xsrfToken(): string | undefined {
  const value = document.cookie.split('; ').find((item) => item.startsWith('XSRF-TOKEN='))?.slice(11);
  return value ? decodeURIComponent(value) : undefined;
}

export async function api<T>(path: string, init: RequestInit = {}): Promise<T> {
  if (!path.startsWith('/') || path.startsWith('//')) throw new Error('Invalid API path.');
  const response = await fetch(path, {
    ...init,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(init.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
      ...(xsrfToken() && init.method && init.method !== 'GET' ? { 'X-XSRF-TOKEN': xsrfToken()! } : {}),
      ...init.headers,
    },
  });
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const message = payload && typeof payload === 'object' && 'message' in payload && typeof payload.message === 'string'
      ? payload.message : `Request failed (${response.status}).`;
    throw new ApiError(response.status, message);
  }
  return payload as T;
}

export async function currentUser(): Promise<CurrentUser> {
  return (await api<{ data: CurrentUser }>('/api/v1/me')).data;
}

export async function switchWorkspace(workspaceId: number): Promise<Workspace> {
  return (await api<{ data: { active_workspace: Workspace } }>('/api/v1/me/workspace', {
    method: 'PUT', body: JSON.stringify({ workspace_id: workspaceId }),
  })).data.active_workspace;
}

export async function logout(): Promise<void> {
  await api('/logout', { method: 'POST' });
}
