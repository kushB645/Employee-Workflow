import { describe, expect, it } from 'vitest';
import { roleFromWorkspace } from './workspace';

describe('workspace boundary', () => {
  it('renders only known workspaces returned by the server', () => {
    expect(roleFromWorkspace({ id: 1, name: 'Employee', permissions: [] })).toBe('Employee');
    expect(roleFromWorkspace({ id: 2, name: 'HR', permissions: [] })).toBe('HR');
    expect(roleFromWorkspace({ id: 3, name: 'Unknown', permissions: [] })).toBeNull();
    expect(roleFromWorkspace(null)).toBeNull();
  });
});
