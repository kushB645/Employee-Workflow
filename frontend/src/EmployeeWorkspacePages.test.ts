import { describe, expect, it } from 'vitest';
import { projectOptionsFromResponse, taskOptionsFromResponse, tcrDraftFromResponse, tcrEntriesFromResponse, tcrMinutesTotal } from './EmployeeWorkspacePages';

describe('employee task timer option mapping', () => {
  it('keeps only active projects from the authorized project API response', () => {
    expect(projectOptionsFromResponse([
      { id: 3, name: 'Field rollout', project_code: 'FIELD-3', status: 'active' },
      { id: 4, name: 'Archived project', status: 'archived' },
      { id: 0, name: 'Invalid project', status: 'active' },
    ])).toEqual([{ id: 3, name: 'Field rollout', project_code: 'FIELD-3' }]);
  });

  it('keeps only eligible tasks directly assigned to the active employee', () => {
    expect(taskOptionsFromResponse([
      { id: 8, project_id: 3, title: 'Review rollout', task_code: 'TASK-8', assigned_employee_id: 12, status: 'in_progress' },
      { id: 9, project_id: 3, title: 'Team task', assigned_employee_id: null, status: 'not_started' },
      { id: 10, project_id: 3, title: 'Done task', assigned_employee_id: 12, status: 'completed' },
      { id: 11, project_id: 3, title: 'Other employee task', assigned_employee_id: 13, status: 'not_started' },
    ], 12)).toEqual([{ id: 8, project_id: 3, title: 'Review rollout', task_code: 'TASK-8', status: 'in_progress' }]);
  });
});

describe('employee TCR response mapping', () => {
  it('maps only a returned entries array and keeps nullable project references empty', () => {
    expect(tcrEntriesFromResponse({ entries: [{ project_id: null }] })).toEqual([]);
    expect(tcrEntriesFromResponse([
      { project_id: 12, project_task_id: null, work_description: 'Reviewed access flow', hours: 1, minutes: 25 },
      null,
    ])).toEqual([{
      project_id: '12', project_task_id: '', work_description: 'Reviewed access flow', work_completed: '',
      start_time: '', hours: 1, minutes: 25, additional_allocation: '', remarks: '',
    }]);
  });

  it('calculates minutes without changing submitted duration values', () => {
    const entries = tcrEntriesFromResponse([
      { work_description: 'Regular', hours: 7, minutes: 30 },
      { work_description: 'After hours', hours: 0, minutes: 45 },
    ]);
    expect(tcrMinutesTotal(entries)).toBe(495);
  });

  it('unwraps the Laravel report/entries envelope returned by draft preparation', () => {
    expect(tcrDraftFromResponse({
      report: { id: 41, status: 'draft' },
      entries: [{ work_description: 'Reviewed submitted session evidence', hours: 2, minutes: 10 }],
    })).toMatchObject({ reportId: 41, status: 'draft', entries: [{ work_description: 'Reviewed submitted session evidence', hours: 2, minutes: 10 }] });
  });
});
