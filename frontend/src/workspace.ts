import type { Workspace } from './api';

export type Role = 'Employee' | 'Team Leader' | 'Manager' | 'HR' | 'Admin';
const roles: readonly string[] = ['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'];

export function roleFromWorkspace(workspace: Workspace | null): Role | null {
  return workspace && roles.includes(workspace.name) ? workspace.name as Role : null;
}
