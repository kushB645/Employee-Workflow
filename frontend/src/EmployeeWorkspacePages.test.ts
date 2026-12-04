import { describe, expect, it } from 'vitest';
import { tcrDraftFromResponse, tcrEntriesFromResponse, tcrMinutesTotal } from './EmployeeWorkspacePages';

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
