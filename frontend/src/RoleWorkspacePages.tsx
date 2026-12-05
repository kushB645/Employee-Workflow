/* eslint-disable react-refresh/only-export-components -- exported route helpers have focused unit coverage. */
import { useMemo, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { ApiError, api, apiBlob } from './api';
import { DesktopPresencePanel } from './DesktopPresencePanel';
import { PolicyManagement } from './PolicyLibrary';
import { activeProvisioningRows, buildEmployeeProvisioningPayload, changeProvisioningDepartment, changeProvisioningOffice, employeeEmploymentTypeOptions, provisioningDesignations, provisioningTeams } from './employeeProvisioning';
import type { Role } from './workspace';

type Item = { label: string; path: string };
type Panel = { title: string; endpoint: string; description?: string };
type Row = Record<string, unknown>;
type PagePayload = { data?: unknown; meta?: Record<string, unknown> };

const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
const dateOffset = (days: number) => { const date = new Date(); date.setDate(date.getDate() + days); return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(date); };
const distanceMeters = (lat1: number, lon1: number, lat2: number, lon2: number) => {
  const radians = (degrees: number) => degrees * Math.PI / 180;
  const latitudeDelta = radians(lat2 - lat1);
  const longitudeDelta = radians(lon2 - lon1);
  const a = Math.sin(latitudeDelta / 2) ** 2 + Math.cos(radians(lat1)) * Math.cos(radians(lat2)) * Math.sin(longitudeDelta / 2) ** 2;
  return 6371008.8 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
};
const period = `from=${dateOffset(-30)}&to=${dateOffset(30)}`;

export function roleWorkspacePanels(role: Role, path: string): Panel[] {
  if (path === '/approvals') return [{ title: 'Scoped approval queue', endpoint: '/api/v1/approvals?per_page=50' }, { title: 'Approval counts', endpoint: '/api/v1/approvals/counts' }];
  if (path === '/notifications') return [{ title: 'Notifications', endpoint: '/api/v1/notifications?per_page=50' }, { title: 'Counts', endpoint: '/api/v1/notifications/counts' }];
  if (path === '/team') return [
    { title: 'Employee directory', endpoint: '/api/v1/employee-directory?per_page=50' },
    { title: 'Reporting scope', endpoint: '/api/v1/project-dashboard/team' },
  ];
  if (path === '/directory') return [{ title: 'Employee directory', endpoint: '/api/v1/employee-directory?per_page=50' }];
  if (path === '/employees') return role === 'Admin' ? [
    { title: 'Archived employees', endpoint: '/api/v1/employees/archived?per_page=50' },
    { title: 'Employee directory', endpoint: '/api/v1/employee-directory?status=active&per_page=50' },
  ] : [{ title: 'Employee directory', endpoint: '/api/v1/employee-directory?per_page=50' }, { title: 'Onboarding review queue', endpoint: '/api/v1/onboarding/review-queue?per_page=50' }];
  if (path === '/onboarding') return [{ title: 'Onboarding review queue', endpoint: '/api/v1/onboarding/review-queue?per_page=50' }, { title: 'Document review queue', endpoint: '/api/v1/onboarding/document-review-queue?per_page=50' }];
  if (path === '/attendance') return [
    { title: 'Attendance discrepancies', endpoint: `/api/v1/attendance/discrepancies?${period}&per_page=50` },
    { title: 'Attendance corrections', endpoint: '/api/v1/attendance/corrections/review-queue?per_page=50' },
  ];
  if (path === '/work-summary') return [{ title: 'Scoped work summary evidence', endpoint: `/api/v1/dashboard?from=${dateOffset(-7)}&to=${today()}` }];
  if (path === '/tcr') return [{ title: 'TCR approvals', endpoint: '/api/v1/approvals?category=tcr&per_page=50' }];
  if (path === '/leave') return [
    { title: 'Leave requests', endpoint: '/api/v1/approvals?category=leave&per_page=50' },
    { title: 'Leave balances', endpoint: '/api/v1/leave/balances?per_page=50' },
    ...(role === 'HR' ? [{ title: 'Leave policies', endpoint: '/api/v1/leave/policies?per_page=50' }] : []),
  ];
  if (path === '/wfh') return [{ title: 'WFH approvals', endpoint: '/api/v1/approvals?category=wfh&per_page=50' }];
  if (path === '/overtime') return [{ title: 'Overtime approvals', endpoint: '/api/v1/approvals?category=overtime&per_page=50' }];
  if (path === '/on-duty') return [{ title: 'Official duty approvals', endpoint: '/api/v1/approvals?category=official_duty&per_page=50' }];
  if (path === '/projects') return [
    { title: 'Projects', endpoint: '/api/v1/projects?per_page=50' },
    { title: 'Team project metrics', endpoint: '/api/v1/project-dashboard/team' },
  ];
  if (path === '/tasks' || path === '/assignments') return [
    { title: 'Assigned projects and tasks', endpoint: '/api/v1/projects?per_page=50' },
    { title: 'Task workload', endpoint: '/api/v1/project-dashboard/team' },
  ];
  if (path === '/meetings') return [{ title: 'Meetings', endpoint: `/api/v1/meetings?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata` }, { title: 'Calendar', endpoint: `/api/v1/calendar?from=${dateOffset(-30)}&to=${dateOffset(60)}&timezone=Asia%2FKolkata&visibility=organization` }];
  if (path === '/performance') return [
    { title: 'Performance records', endpoint: '/api/v1/performance/records?per_page=50' },
    { title: 'KPI cycles', endpoint: '/api/v1/performance/cycles?per_page=50' },
  ];
  if (path === '/salary') return [{ title: 'Salary records', endpoint: '/api/v1/salary/history?per_page=50' }, { title: 'Incentive approvals', endpoint: '/api/v1/approvals?category=incentive&per_page=50' }];
  if (path === '/finance') return [];
  if (path === '/assets') return [];
  if (path === '/exit') return [];
  if (path === '/import') return [];
  if (path === '/policies') return [
    ...(['Admin', 'HR'].includes(role) ? [] : [{ title: 'Policies', endpoint: '/api/v1/onboarding/policies?per_page=50' }]),
    { title: 'Notices', endpoint: '/api/v1/hr/notices?per_page=50' },
  ];
  if (path === '/notices') return [{ title: 'Notices', endpoint: '/api/v1/hr/notices?per_page=50' }];
  if (path === '/reports') return role === 'Admin'
    ? [{ title: 'Finance report', endpoint: '/api/v1/finance/reports' }, { title: 'Attendance discrepancy report', endpoint: `/api/v1/attendance/discrepancies?${period}&per_page=50` }]
    : [{ title: 'Attendance discrepancy report', endpoint: `/api/v1/attendance/discrepancies?${period}&per_page=50` }, { title: 'Employee directory report', endpoint: '/api/v1/employee-directory?per_page=50' }];
  if (path === '/organization') return [
    { title: 'Departments', endpoint: '/api/v1/organization/departments?per_page=50' },
    { title: 'Designations', endpoint: '/api/v1/organization/designations?per_page=50' },
    { title: 'Teams', endpoint: '/api/v1/organization/teams?per_page=50' },
    { title: 'Organization chart', endpoint: '/api/v1/organization/chart?per_page=50' },
  ];
  if (path === '/offices') return [{ title: 'Offices', endpoint: '/api/v1/organization/offices?per_page=50' }];
  if (path === '/devices') return [{ title: 'Desktop devices', endpoint: '/api/v1/desktop/devices?per_page=50' }];
  if (path === '/permissions') return [{ title: 'Available workspaces and permissions', endpoint: '/api/v1/me/workspaces' }];
  if (path === '/settings') return [
    { title: 'System configuration', endpoint: '/api/v1/admin/system-settings' },
    { title: 'Notification rules', endpoint: '/api/v1/admin/notification-rules' },
  ];
  if (path === '/automations') return [
    { title: 'Automation rules', endpoint: '/api/v1/admin/automations' },
    { title: 'Execution history', endpoint: '/api/v1/admin/automations/executions?limit=50' },
  ];
  if (path === '/shifts') return [{ title: 'Shifts', endpoint: '/api/v1/shifts?per_page=50' }, { title: 'Work schedules', endpoint: '/api/v1/work-schedules?per_page=50' }];
  return [];
}

export const employeeExitApi = {
  history: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/exits`,
  start: '/api/v1/employee-exits',
  complete: (exitId: string) => `/api/v1/employee-exits/${encodeURIComponent(exitId)}/complete`,
};

export function attendanceExportApi(employeeId: string, from: string, to: string, kind: 'attendance' | 'activity'): string {
  const endpoint = kind === 'activity' ? 'activity-export' : 'export';
  const query = new URLSearchParams({ from, to });
  return `/api/v1/attendance/employees/${encodeURIComponent(employeeId)}/${endpoint}?${query.toString()}`;
}

export const automationApi = {
  rules: '/api/v1/admin/automations',
  executions: '/api/v1/admin/automations/executions?limit=50',
  update: (type: string) => `/api/v1/admin/automations/${encodeURIComponent(type)}`,
  retry: (executionId: string) => `/api/v1/admin/automations/executions/${encodeURIComponent(executionId)}/retry`,
};

export const notificationRuleApi = {
  rules: '/api/v1/admin/notification-rules',
  update: (event: string) => `/api/v1/admin/notification-rules/${encodeURIComponent(event)}`,
  history: (event: string) => `/api/v1/admin/notification-rules/${encodeURIComponent(event)}/history`,
};

export const officeGeofenceApi = {
  offices: '/api/v1/organization/offices?per_page=100',
  create: '/api/v1/organization/offices',
  update: (officeId: string) => `/api/v1/organization/offices/${encodeURIComponent(officeId)}`,
  employees: '/api/v1/employee-directory?status=active&per_page=100',
  assignments: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/office-assignments?per_page=20`,
  assign: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/office-assignments`,
  cancelAssignment: (employeeId: string, assignmentId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/office-assignments/${encodeURIComponent(assignmentId)}/cancel`,
};

export const shiftScheduleApi = {
  shifts: '/api/v1/shifts?per_page=100',
  createShift: '/api/v1/shifts',
  publishShift: (shiftId: string) => `/api/v1/shifts/${encodeURIComponent(shiftId)}/publish`,
  archiveShift: (shiftId: string) => `/api/v1/shifts/${encodeURIComponent(shiftId)}/archive`,
  schedules: '/api/v1/work-schedules?per_page=100',
  createSchedule: '/api/v1/work-schedules',
  setDay: (scheduleId: string, day: string) => `/api/v1/work-schedules/${encodeURIComponent(scheduleId)}/days/${encodeURIComponent(day)}`,
  publishSchedule: (scheduleId: string) => `/api/v1/work-schedules/${encodeURIComponent(scheduleId)}/publish`,
  assignEmployee: (employeeId: string) => `/api/v1/employees/${encodeURIComponent(employeeId)}/shift-assignments`,
};

export const teamLeadershipApi = {
  teams: '/api/v1/organization/teams?status=active&per_page=100',
  members: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/members?per_page=100`,
  current: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leader`,
  history: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leadership-history?per_page=50`,
  assign: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leader-assignments`,
  remove: (teamId: string, assignmentId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/leader-assignments/${encodeURIComponent(assignmentId)}/remove`,
};

export const teamMembershipApi = {
  assign: (teamId: string) => `/api/v1/organization/teams/${encodeURIComponent(teamId)}/members`,
  history: (employeeId: string) => `/api/v1/organization/employees/${encodeURIComponent(employeeId)}/team-history`,
};

function rows(payload: unknown): Row[] {
  if (Array.isArray(payload)) return payload.filter((row): row is Row => Boolean(row) && typeof row === 'object');
  if (!payload || typeof payload !== 'object') return payload === undefined ? [] : [{ value: payload }];
  const object = payload as Record<string, unknown>;
  if (Array.isArray(object.data)) return rows(object.data);
  if (Array.isArray(object.items)) return rows(object.items);
  if (object.data && typeof object.data === 'object') return [object.data as Row];
  return [object];
}

export function safeFields(row: Row): [string, string][] {
  return Object.entries(row).filter(([key]) => !/password|token|secret|credential|private|raw_payload|content_path|storage_key/i.test(key))
    .filter(([key]) => !(key === 'id' && [row.name, row.employee_name].some((name) => typeof name === 'string' && name.length > 0)))
    .filter(([key]) => !(key.endsWith('_id') && Object.hasOwn(row, `${key.slice(0, -3)}_name`)))
    .map(([key, value]) => [key.replaceAll('_', ' '), typeof value === 'object' && value !== null ? JSON.stringify(sanitize(value)) : String(value ?? '—')]);
}

function sanitize(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(sanitize);
  if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value as Record<string, unknown>)
    .filter(([key]) => !/password|token|secret|credential|private|raw_payload|content_path|storage_key/i.test(key))
    .map(([key, item]) => [key, sanitize(item)]));
  return value;
}

type DashboardMetric = { label: string; value: string };
type DashboardRow = { label: string; details: DashboardMetric[] };
type DashboardGroup = { title: string; rows: DashboardRow[]; totalCount: number };
type DashboardPresentation = { metrics: DashboardMetric[]; groups: DashboardGroup[] };

const dashboardSectionTitles: Record<string, string> = {
  attendance_discrepancies: 'Attendance discrepancies', attendance_trend: 'Attendance trend',
  current_work_status: 'Current work status', desktop_connectivity: 'Desktop connectivity',
  employee_exits: 'Employee exits', employee_imports: 'Employee imports',
  orientation_completion: 'Orientation completion', policy_compliance: 'Policy compliance',
  project_task_workload: 'Project and task workload', recorded_task_duration: 'Recorded task time',
  task_time_day: 'Task time today', task_timer: 'Current task timer', work_summaries: 'Work summaries',
};

const dashboardFieldTitles: Record<string, string> = {
  active_assignment_count: 'Assigned assets', active_devices: 'Active devices', active_required_policies: 'Required policies',
  active_task_count: 'Active tasks', approved_minutes: 'Approved minutes', archived: 'Archived',
  archived_employees: 'Archived employees', attended_count: 'Meetings attended', available_slip_count: 'Available salary slips',
  closed_interval_count: 'Completed task timers', count: 'Count', department: 'Department', employee_acceptances: 'Policy acceptances',
  employee_count: 'Employees', in_session: 'Working now', missing_acceptances: 'Missing policy acceptances',
  on_break: 'On break', open_count: 'Open cases', overdue_task_count: 'Overdue tasks', pending: 'Draft summaries',
  pending_count: 'Pending', pending_review_count: 'Pending review', recorded_days: 'Attendance days',
  recorded_sessions: 'Work sessions', recorded_seconds: 'Recorded time', recorded_task_seconds: 'Task time recorded',
  review_count: 'Performance reviews', submitted_count: 'Submitted summaries', unread_count: 'Unread notifications',
  unallocated_work_seconds: 'Unallocated work time', upcoming_or_recent_count: 'Meetings',
};

const hiddenDashboardFields = /^(id|.*_id|basis|.*_basis|duration_notice|generated_at_utc|work_date|work_timezone|endpoint|status)$/i;

function dashboardTitle(key: string): string {
  return dashboardSectionTitles[key] ?? key.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function dashboardFieldTitle(key: string, sectionKey: string): string {
  if (key === 'total' && sectionKey === 'approvals') return 'Pending approvals';
  if (key === 'pending_count' && sectionKey === 'invitations') return 'Pending invitations';
  if (key === 'pending_count' && sectionKey === 'work_summaries') return 'Draft summaries';
  return dashboardFieldTitles[key] ?? dashboardTitle(key);
}

function dashboardValue(key: string, value: unknown): string {
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  if (typeof value === 'number' && Number.isFinite(value)) {
    if (key.endsWith('_seconds')) {
      const minutes = Math.floor(value / 60);
      const hours = Math.floor(minutes / 60);
      const remainingMinutes = minutes % 60;
      return hours ? `${hours} h ${remainingMinutes} min` : `${remainingMinutes} min`;
    }
    return new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 }).format(value);
  }
  if (typeof value === 'string') {
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
      const date = new Date(`${value}T00:00:00Z`);
      return new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'UTC' }).format(date);
    }
    return value.replaceAll('_', ' ');
  }
  return String(value ?? '—');
}

function recordRows(key: string, value: unknown): DashboardGroup | null {
  if (!Array.isArray(value) || value.length === 0) return null;
  const rows = value.filter((item): item is Record<string, unknown> => Boolean(item) && typeof item === 'object' && !Array.isArray(item));
  if (rows.length === 0) return null;
  return {
    title: dashboardTitle(key),
    totalCount: rows.length,
    rows: rows.slice(0, 5).map((row) => {
      const labelField = ['name', 'title', 'work_date', 'status', 'period'].find((field) => row[field] !== undefined && row[field] !== null);
      const details = Object.entries(row)
        .filter(([field, item]) => field !== labelField && !hiddenDashboardFields.test(field) && (typeof item === 'number' || typeof item === 'boolean' || typeof item === 'string'))
        .slice(0, 3)
        .map(([field, item]) => ({ label: dashboardFieldTitle(field, key), value: dashboardValue(field, item) }));
      return {
        label: labelField ? dashboardValue(labelField, row[labelField]) : 'Record',
        details,
      };
    }),
  };
}

export function dashboardPresentation(sectionKey: string, data: unknown): DashboardPresentation {
  const metrics: DashboardMetric[] = [];
  const groups: DashboardGroup[] = [];
  if (Array.isArray(data)) {
    const group = recordRows(sectionKey, data);
    if (group) groups.push(group);
  }
  const visit = (value: unknown, parentKey = ''): void => {
    if (!value || typeof value !== 'object') return;
    if (Array.isArray(value)) return;
    for (const [key, item] of Object.entries(value as Record<string, unknown>)) {
      if (hiddenDashboardFields.test(key) || item === null || item === undefined) continue;
      if (key === 'status_counts' || key.endsWith('_status_counts') || key === 'by_category') {
        if (Array.isArray(item)) {
          const countRows = item.filter((entry): entry is Record<string, unknown> => Boolean(entry) && typeof entry === 'object' && !Array.isArray(entry));
          countRows.forEach((entry) => {
            const statusKey = typeof entry.status === 'string' ? entry.status : typeof entry.category === 'string' ? entry.category : null;
            const count = typeof entry.total === 'number' ? entry.total : typeof entry.count === 'number' ? entry.count : null;
            if (statusKey && count !== null) metrics.push({ label: dashboardTitle(statusKey), value: dashboardValue('total', count) });
          });
        } else if (item && typeof item === 'object') {
          Object.entries(item as Record<string, unknown>).forEach(([status, count]) => {
            if (typeof count === 'number') metrics.push({ label: dashboardTitle(status), value: dashboardValue('total', count) });
          });
        }
        continue;
      }
      if (Array.isArray(item)) {
        const group = recordRows(key, item);
        if (group) groups.push(group);
        continue;
      }
      if (item && typeof item === 'object') {
        visit(item, key);
        continue;
      }
      if (typeof item === 'number' || typeof item === 'boolean' || typeof item === 'string') {
        metrics.push({ label: dashboardFieldTitle(key, sectionKey || parentKey), value: dashboardValue(key, item) });
      }
    }
  };
  visit(data);
  return { metrics, groups };
}

function DashboardSectionCard({ sectionKey, section }: { sectionKey: string; section: Record<string, unknown> }) {
  const title = dashboardTitle(sectionKey);
  if (section.status !== undefined && section.status !== 'ready') {
    return <section className="glass-card employee-data-card role-dashboard-card"><h2>{title}</h2><p className="dashboard-empty">This information is not available in the active workspace.</p></section>;
  }
  if (sectionKey === 'desktop_presence' || sectionKey === 'desktop_connectivity') return <DesktopPresencePanel />;
  const presentation = dashboardPresentation(sectionKey, section.data);
  const emptyCopy: Record<string, string> = {
    attendance_trend: 'No attendance was recorded in this reporting period.',
    approvals: 'There are no pending approvals.',
    projects: 'No project activity is available for this workspace yet.',
    workforce: 'No workforce records are available yet.',
    task_timer: 'No task timer is currently running.',
  };
  const empty = presentation.metrics.length === 0 && presentation.groups.length === 0;
  return <section className="glass-card employee-data-card role-dashboard-card"><h2>{title}</h2>
    {empty ? <p className="dashboard-empty">{emptyCopy[sectionKey] ?? `No ${title.toLowerCase()} data is available for this reporting period.`}</p> : <>
      {presentation.metrics.length > 0 && <dl className="dashboard-metrics">{presentation.metrics.map((metric, index) => <div className="dashboard-metric" key={`${metric.label}:${index}`}><dt>{metric.label}</dt><dd>{metric.value}</dd></div>)}</dl>}
      {presentation.groups.map((group) => <div className="dashboard-group" key={group.title}><h3>{group.title}</h3><ul>{group.rows.map((row, index) => <li key={`${row.label}:${index}`}><strong>{row.label}</strong>{row.details.length > 0 && <span>{row.details.map((item) => `${item.label}: ${item.value}`).join(' · ')}</span>}</li>)}</ul>{group.totalCount > group.rows.length && <p className="dashboard-more">Showing {group.rows.length} of {group.totalCount} records.</p>}</div>)}
    </>}
  </section>;
}

function DataPanel({ panel, data, error, pending, retry }: { panel: Panel; data?: PagePayload; error: boolean; pending: boolean; retry: () => void }) {
  const values = rows(data?.data);
  return <section className="glass-card employee-data-card role-data-panel"><h2>{panel.title}</h2>
    {panel.description && <p>{panel.description}</p>}
    {pending ? <p role="status">Loading authorized records…</p> : error ? <><p role="alert" className="status error">{error ? 'This resource is unavailable to the active workspace or could not be loaded.' : ''}</p><button className="secondary-button" onClick={retry}>Retry</button></>
      : values.length === 0 ? <p className="status">No records returned for this workspace.</p>
        : <div className="employee-table-wrap"><table><thead><tr><th>Record</th><th>Details</th></tr></thead><tbody>{values.map((row, index) => <tr key={String(row.id ?? row.employee_id ?? index)}><td>{String(row.name ?? row.employee_name ?? row.title ?? row.employee_number ?? row.id ?? `Record ${index + 1}`)}</td><td>{safeFields(row).map(([key, value]) => <span className="role-field" key={key}><b>{key}:</b> {value}</span>)}</td></tr>)}</tbody></table></div>}
  </section>;
}

function ApprovalQueue() {
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: ['role-approval-queue'], queryFn: () => api<PagePayload>('/api/v1/approvals?per_page=50') });
  const [reasons, setReasons] = useState<Record<string, string>>({}); const [choices, setChoices] = useState<Record<string, string>>({}); const [minutes, setMinutes] = useState<Record<string, string>>({});
  const decision = useMutation({ mutationFn: ({ category, id, value, approvedMinutes }: { category: string; id: string; value: string; approvedMinutes?: number }) => api(`/api/v1/approvals/${encodeURIComponent(category)}/${encodeURIComponent(id)}/decision`, { method: 'POST', body: JSON.stringify({ decision: value, reason: reasons[`${category}:${id}`]?.trim(), ...(approvedMinutes ? { approved_minutes: approvedMinutes } : {}) }) }), onSuccess: () => { void queryClient.invalidateQueries({ queryKey: ['role-approval-queue'] }); } });
  const items = rows(query.data?.data).filter((row) => typeof row.category === 'string' && (row.request_id !== undefined || row.id !== undefined));
  return <section className="glass-card employee-data-card"><h2>Approval actions</h2>{query.isError && <p role="alert" className="status error">Approval queue unavailable for this workspace.</p>}{query.isPending && <p role="status">Loading approval queue…</p>}
    {items.map((row, index) => { const category = String(row.category); const id = String(row.request_id ?? row.id); const key = `${category}:${id}`; const selected = choices[key] ?? 'approved'; const options = category === 'tcr' ? ['approved', 'rejected', 'clarification_requested'] : category === 'leave' ? ['approved', 'rejected', 'clarification_requested'] : ['approved', 'rejected']; return <form className="role-approval-row" key={key || index} onSubmit={(event) => event.preventDefault()}><p><strong>{category}</strong> · {safeFields(row).slice(0, 5).map(([k, v]) => `${k}: ${v}`).join(' · ')}</p><label>Decision<select value={selected} onChange={(event) => setChoices((current) => ({ ...current, [key]: event.target.value }))}>{options.map((option) => <option key={option} value={option}>{option.replaceAll('_', ' ')}</option>)}</select></label>{category === 'overtime' && selected === 'approved' && <label>Approved minutes<input required type="number" min="1" max="65535" value={minutes[key] ?? ''} onChange={(event) => setMinutes((current) => ({ ...current, [key]: event.target.value }))} /></label>}<label>Decision reason<textarea required minLength={3} maxLength={2000} value={reasons[key] ?? ''} onChange={(event) => setReasons((current) => ({ ...current, [key]: event.target.value }))} /></label><div className="role-action-row"><button className="primary-button" disabled={!reasons[key]?.trim() || (category === 'overtime' && selected === 'approved' && !minutes[key]) || decision.isPending} onClick={() => decision.mutate({ category, id, value: selected, ...(category === 'overtime' && selected === 'approved' ? { approvedMinutes: Number(minutes[key]) } : {}) })}>Submit decision</button></div></form>; })}
    {decision.isError && <p role="alert" className="status error">{decision.error instanceof ApiError ? decision.error.message : 'Decision was not saved.'}</p>}{decision.isSuccess && <p role="status">Decision saved and history refreshed.</p>}</section>;
}

function ImportPreview() {
  const client = useQueryClient(); const [file, setFile] = useState<File | null>(null); const [batchId, setBatchId] = useState('');
  const preview = useMutation({ mutationFn: (upload: File) => { const form = new FormData(); form.set('file', upload); return api<PagePayload>('/api/v1/employee-imports/preview', { method: 'POST', body: form }); }, onSuccess: (data) => { const record = rows(data.data)[0]; if (record?.id) setBatchId(String(record.id)); } });
  const confirm = useMutation({ mutationFn: () => api(`/api/v1/employee-imports/${encodeURIComponent(batchId)}/confirm`, { method: 'POST', body: JSON.stringify({}) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['role-panels'] }); } });
  return <section className="glass-card"><h2>Employee import validation</h2><p>Preview validates the file before the backend can confirm its batch.</p><form onSubmit={(event: FormEvent) => { event.preventDefault(); if (file) preview.mutate(file); }} className="role-form"><label>Import file<input required type="file" onChange={(event) => setFile(event.target.files?.[0] ?? null)} /></label><button className="primary-button" disabled={!file || preview.isPending}>Validate preview</button></form>
    {preview.isError && <p role="alert" className="status error">{preview.error instanceof ApiError ? preview.error.message : 'Preview failed.'}</p>}{preview.data && <div className="role-preview"><p role="status">Preview returned by the server. Review errors and warnings before confirming.</p><pre>{JSON.stringify(preview.data.data, null, 2)}</pre>{batchId && <button className="secondary-button" disabled={confirm.isPending} onClick={() => confirm.mutate()}>Confirm validated batch</button>}</div>}{confirm.isError && <p role="alert" className="status error">{confirm.error instanceof ApiError ? confirm.error.message : 'Import confirmation failed.'}</p>}</section>;
}

function EmployeeLifecycle() {
  const client = useQueryClient(); const query = useQuery({ queryKey: ['role-panels', '/api/v1/employees/archived?per_page=50'], queryFn: () => api<PagePayload>('/api/v1/employees/archived?per_page=50') });
  const [proof, setProof] = useState<Record<string, string>>({});
  const restore = useMutation({ mutationFn: ({ id, reactivate }: { id: string; reactivate: boolean }) => api(`/api/v1/employees/${reactivate ? '' : 'archived/'}${encodeURIComponent(id)}/${reactivate ? 'reactivate' : 'restore'}`, { method: 'POST', body: JSON.stringify({ current_password: proof[`${id}:password`], mfa_code: proof[`${id}:mfa`], reason: proof[`${id}:reason`], confirmation: proof[`${id}:confirmation`] }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['role-panels'] }); } });
  const values = rows(query.data?.data);
  return <section className="glass-card employee-data-card"><h2>Archived employees</h2>{query.isError && <p role="alert" className="status error">Archived employee list unavailable.</p>}{values.map((row, i) => { const id = String(row.id ?? row.employee_id ?? i); return <div className="role-lifecycle-row" key={id}><p>{safeFields(row).map(([k,v]) => `${k}: ${v}`).join(' · ')}</p><label>Reason<input minLength={10} value={proof[`${id}:reason`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:reason`]: e.target.value }))} /></label><label>Type employee number to confirm<input required value={proof[`${id}:confirmation`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:confirmation`]: e.target.value }))} /></label><label>Current password<input type="password" autoComplete="current-password" value={proof[`${id}:password`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:password`]: e.target.value }))} /></label><label>MFA code (when required)<input inputMode="numeric" value={proof[`${id}:mfa`] ?? ''} onChange={(e) => setProof((s) => ({ ...s, [`${id}:mfa`]: e.target.value }))} /></label><div className="role-action-row"><button className="secondary-button" disabled={!proof[`${id}:password`] || !proof[`${id}:reason`] || !proof[`${id}:confirmation`] || restore.isPending} onClick={() => restore.mutate({ id, reactivate: false })}>Restore archived record</button><button className="primary-button" disabled={!proof[`${id}:password`] || !proof[`${id}:reason`] || !proof[`${id}:confirmation`] || restore.isPending} onClick={() => restore.mutate({ id, reactivate: true })}>Reactivate account</button></div></div>; })}{restore.isError && <p role="alert" className="status error">{restore.error instanceof ApiError ? restore.error.message : 'Lifecycle action was not completed.'}</p>}{restore.isSuccess && <p role="status">Lifecycle change saved. Account access remains subject to server eligibility checks.</p>}</section>;
}

function EmployeeExitManagement() {
  const client = useQueryClient();
  const employees = useQuery({
    queryKey: ['employee-exit-directory'],
    queryFn: () => api<PagePayload>('/api/v1/employee-directory?per_page=100'),
  });
  const [employeeId, setEmployeeId] = useState('');
  const [form, setForm] = useState({
    exit_type: 'resignation',
    notice_given_on: '',
    last_working_day: '',
    reason: '',
  });
  const [confirmationReasons, setConfirmationReasons] = useState<Record<string, string>>({});
  const history = useQuery({
    queryKey: ['employee-exit-history', employeeId],
    enabled: Boolean(employeeId),
    queryFn: () => api<PagePayload>(employeeExitApi.history(employeeId)),
  });
  const start = useMutation({
    mutationFn: ({ employeeId: selectedEmployeeId, values }: { employeeId: string; values: typeof form }) => api(employeeExitApi.start, {
      method: 'POST',
      body: JSON.stringify({ employee_id: Number(selectedEmployeeId), ...values }),
    }),
    onSuccess: (_, variables) => {
      setForm({ exit_type: 'resignation', notice_given_on: '', last_working_day: '', reason: '' });
      void client.invalidateQueries({ queryKey: ['employee-exit-history', variables.employeeId] });
    },
  });
  const complete = useMutation({
    mutationFn: ({ exitId, reason }: { employeeId: string; exitId: string; reason: string }) => api(employeeExitApi.complete(exitId), {
      method: 'POST',
      body: JSON.stringify({ confirmation_reason: reason }),
    }),
    onSuccess: (_, variables) => {
      void client.invalidateQueries({ queryKey: ['employee-exit-history', variables.employeeId] });
      void client.invalidateQueries({ queryKey: ['employee-exit-directory'] });
    },
  });
  const employeeRows = rows(employees.data?.data);
  const exitRows = rows(history.data?.data);

  return <section className="glass-card employee-data-card">
    <h2>Employee exit and clearance</h2>
    <p>Exit dates, asset clearance, open tasks and pending approvals are checked by the server before completion.</p>
    <label className="role-form">Employee
      <select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}>
        <option value="">Select an employee</option>
        {employeeRows.map((employee, index) => {
          const id = String(employee.id ?? employee.employee_id ?? '');
          if (!id) return null;
          return <option key={id || index} value={id}>{String(employee.name ?? employee.employee_number ?? id)}</option>;
        })}
      </select>
    </label>
    {employees.isPending && <p role="status">Loading employees within your authorized scope…</p>}
    {employees.isError && <p role="alert" className="status error">The authorized employee directory is unavailable.</p>}
    {!employees.isPending && !employees.isError && employeeRows.length === 0 && <p className="status">No employees are available within this workspace scope.</p>}

    <form className="role-form" onSubmit={(event) => { event.preventDefault(); start.mutate({ employeeId, values: form }); }}>
      <label>Exit type<select required value={form.exit_type} onChange={(event) => setForm({ ...form, exit_type: event.target.value })}>
        <option value="resignation">Resignation</option><option value="termination">Termination</option>
        <option value="retirement">Retirement</option><option value="contract_end">Contract end</option><option value="other">Other</option>
      </select></label>
      <label>Notice given on<input required type="date" value={form.notice_given_on} onChange={(event) => setForm({ ...form, notice_given_on: event.target.value })} /></label>
      <label>Last working day<input required type="date" min={form.notice_given_on || undefined} value={form.last_working_day} onChange={(event) => setForm({ ...form, last_working_day: event.target.value })} /></label>
      <label>Reason<textarea required minLength={10} maxLength={5000} value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} /></label>
      <button className="primary-button" disabled={!employeeId || employees.isError || start.isPending}>Start exit process</button>
    </form>
    {start.isError && <p role="alert" className="status error">{start.error instanceof ApiError ? start.error.message : 'The exit process could not be started.'}</p>}
    {start.isSuccess && <p role="status">Exit process created. The employee remains subject to server-side access and eligibility rules until completion.</p>}

    {employeeId && <div className="role-lifecycle-list">
      <h3>Exit history</h3>
      {history.isPending && <p role="status">Loading exit history…</p>}
      {history.isError && <p role="alert" className="status error">Exit history is unavailable for this employee or workspace.</p>}
      {!history.isPending && !history.isError && exitRows.length === 0 && <p className="status">No exit records are available for this employee.</p>}
      {exitRows.map((exit, index) => {
        const id = String(exit.id ?? '');
        const canComplete = Boolean(id && ['notice_period', 'pending_clearance'].includes(String(exit.status)));
        return <div className="role-lifecycle-row" key={id || index}>
          <p>{safeFields(exit).map(([key, value]) => `${key}: ${value}`).join(' · ')}</p>
          {canComplete && <>
            <label>Completion confirmation reason
              <textarea minLength={20} maxLength={2000} value={confirmationReasons[id] ?? ''}
                onChange={(event) => setConfirmationReasons({ ...confirmationReasons, [id]: event.target.value })} />
            </label>
            <button className="secondary-button" disabled={(confirmationReasons[id]?.trim().length ?? 0) < 20 || complete.isPending}
              onClick={() => complete.mutate({ employeeId, exitId: id, reason: confirmationReasons[id]!.trim() })}>
              Complete after clearance
            </button>
          </>}
        </div>;
      })}
      {complete.isError && <p role="alert" className="status error">{complete.error instanceof ApiError ? complete.error.message : 'Exit completion was not accepted.'}</p>}
      {complete.isSuccess && <p role="status">Exit completion saved by the server. The archived employee is retained in historical records.</p>}
    </div>}
  </section>;
}

function AttendanceExportPanel() {
  const employees = useQuery({
    queryKey: ['attendance-export-employees'],
    queryFn: () => api<PagePayload>('/api/v1/employee-directory?per_page=100'),
  });
  const [employeeId, setEmployeeId] = useState('');
  const [kind, setKind] = useState<'attendance' | 'activity'>('attendance');
  const [from, setFrom] = useState(dateOffset(-30));
  const [to, setTo] = useState(today());
  const [notice, setNotice] = useState('');
  const exportFile = useMutation({
    mutationFn: async () => ({ blob: await apiBlob(attendanceExportApi(employeeId, from, to, kind)), employeeId, from, to, kind }),
    onSuccess: ({ blob, employeeId: selectedEmployee, from: startDate, to: endDate, kind: exportKind }) => {
      const objectUrl = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = objectUrl;
      link.download = `${exportKind}-${selectedEmployee}-${startDate}-${endDate}.csv`;
      link.rel = 'noopener';
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);
      setNotice('The authorized CSV export was downloaded.');
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Attendance export is unavailable for this employee or workspace.'),
  });
  const employeeRows = rows(employees.data?.data);
  const fromTime = Date.parse(`${from}T00:00:00Z`);
  const toTime = Date.parse(`${to}T00:00:00Z`);
  const rangeDays = Number.isFinite(fromTime) && Number.isFinite(toTime) ? (toTime - fromTime) / 86_400_000 : Number.POSITIVE_INFINITY;
  const rangeValid = Boolean(from && to && rangeDays >= 0 && rangeDays <= (kind === 'activity' ? 30 : 365));

  return <section className="glass-card employee-action-form">
    <h2>Export attendance evidence</h2>
    <p>Exports are authorized and bounded by the server. Activity evidence is not a productivity score.</p>
    {employees.isPending && <p role="status">Loading employees within your authorized scope…</p>}
    {employees.isError && <p role="alert" className="status error">The authorized employee directory is unavailable.</p>}
    {!employees.isPending && !employees.isError && employeeRows.length === 0 && <p className="status">No employees are available within this workspace scope.</p>}
    <div className="role-form">
      <label>Employee<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}>
        <option value="">Select an employee</option>
        {employeeRows.map((employee, index) => {
          const id = String(employee.id ?? employee.employee_id ?? '');
          if (!id) return null;
          return <option key={id || index} value={id}>{String(employee.name ?? employee.employee_number ?? id)}</option>;
        })}
      </select></label>
      <label>Export type<select value={kind} onChange={(event) => setKind(event.target.value as 'attendance' | 'activity')}>
        <option value="attendance">Attendance days (up to 366 days)</option>
        <option value="activity">Work activity (up to 31 days)</option>
      </select></label>
      <label>From<input type="date" required value={from} max={to || undefined} onChange={(event) => setFrom(event.target.value)} /></label>
      <label>To<input type="date" required value={to} min={from || undefined} onChange={(event) => setTo(event.target.value)} /></label>
      <button className="primary-button" disabled={!employeeId || !rangeValid || employees.isError || exportFile.isPending}
        onClick={() => { setNotice(''); exportFile.mutate(); }}>
        {exportFile.isPending ? 'Preparing export…' : 'Download CSV'}
      </button>
    </div>
    {notice && <p role={exportFile.isError ? 'alert' : 'status'} className={exportFile.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function AutomationControlCentre() {
  const client = useQueryClient();
  const rules = useQuery({ queryKey: ['admin-automation-rules'], queryFn: () => api<PagePayload>(automationApi.rules) });
  const executions = useQuery({ queryKey: ['admin-automation-executions'], queryFn: () => api<PagePayload>(automationApi.executions) });
  const [proof, setProof] = useState({ current_password: '', mfa_code: '' });
  const [reasons, setReasons] = useState<Record<string, string>>({});
  const [desiredStates, setDesiredStates] = useState<Record<string, boolean>>({});
  const configure = useMutation({
    mutationFn: ({ rule, enabled, reason }: { rule: Row; enabled: boolean; reason: string }) => api(automationApi.update(String(rule.type)), {
      method: 'PUT',
      body: JSON.stringify({
        expected_version: Number(rule.version ?? 0), enabled,
        current_password: proof.current_password,
        ...(proof.mfa_code ? { mfa_code: proof.mfa_code } : {}),
        reason: reason.trim(),
      }),
    }),
    onSuccess: () => {
      setProof({ current_password: '', mfa_code: '' });
      setReasons({});
      setDesiredStates({});
      void client.invalidateQueries({ queryKey: ['admin-automation-rules'] });
      void client.invalidateQueries({ queryKey: ['admin-automation-executions'] });
    },
  });
  const retry = useMutation({
    mutationFn: (executionId: string) => api(automationApi.retry(executionId), {
      method: 'POST',
      body: JSON.stringify({ current_password: proof.current_password, ...(proof.mfa_code ? { mfa_code: proof.mfa_code } : {}) }),
    }),
    onSuccess: () => {
      setProof({ current_password: '', mfa_code: '' });
      void client.invalidateQueries({ queryKey: ['admin-automation-executions'] });
    },
  });
  const ruleRows = rows(rules.data?.data);
  const executionRows = rows(executions.data?.data);
  const proofReady = proof.current_password.length > 0 && (!proof.mfa_code || /^\d{6}$/.test(proof.mfa_code));

  return <div className="role-task-workspace">
    <section className="glass-card employee-action-form">
      <h2>Automation rules</h2>
      <p>Only the server-supported reminder automations are available here. Changes require current-password confirmation, a reason and MFA when the account requires it.</p>
      {rules.isPending && <p role="status">Loading automation rules…</p>}
      {rules.isError && <p role="alert" className="status error">Automation rules are unavailable for the active Admin workspace.</p>}
      {!rules.isPending && !rules.isError && ruleRows.length === 0 && <p className="status">No supported automation rules are configured.</p>}
      {ruleRows.map((rule, index) => {
        const type = String(rule.type ?? '');
        const currentEnabled = Boolean(rule.enabled);
        const enabled = desiredStates[type] ?? currentEnabled;
        const reason = reasons[type] ?? '';
        return <article className="role-lifecycle-row" key={type || index}>
          <h3>{type.replaceAll('_', ' ')}</h3>
          <p>Status: {String(rule.status ?? 'unknown')} · version {String(rule.version ?? 0)} · notification rule {rule.notification_enabled ? 'enabled' : 'disabled'}</p>
          <p>Reminder timing: {String(rule.after_minutes ?? 'not configured')} minutes after trigger; repeat {String(rule.repeat_minutes ?? 'not configured')} minutes.</p>
          <label>New state<select aria-label={`Automation state for ${type}`} value={enabled ? 'enabled' : 'disabled'} onChange={(event) => {
            const nextEnabled = event.target.value === 'enabled';
            setDesiredStates({ ...desiredStates, [type]: nextEnabled });
          }}>
            <option value="enabled">Enabled</option><option value="disabled">Disabled</option>
          </select></label>
          <label>Change reason<textarea minLength={10} maxLength={500} value={reason} onChange={(event) => setReasons({ ...reasons, [type]: event.target.value })} /></label>
          <button className="secondary-button" disabled={!proofReady || reason.trim().length < 10 || configure.isPending || enabled === currentEnabled}
            onClick={() => configure.mutate({ rule, enabled, reason })}>
            Save automation state
          </button>
        </article>;
      })}
      <div className="role-form">
        <label>Current password<input type="password" autoComplete="current-password" value={proof.current_password} onChange={(event) => setProof({ ...proof, current_password: event.target.value })} /></label>
        <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof.mfa_code} onChange={(event) => setProof({ ...proof, mfa_code: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
      </div>
      {configure.isError && <p role="alert" className="status error">{configure.error instanceof ApiError ? configure.error.message : 'Automation configuration was not saved.'}</p>}
      {configure.isSuccess && <p role="status">Automation configuration saved. The server returned a new version.</p>}
    </section>

    <section className="glass-card employee-data-card">
      <h2>Execution history</h2>
      {executions.isPending && <p role="status">Loading automation executions…</p>}
      {executions.isError && <p role="alert" className="status error">Execution history is unavailable.</p>}
      {!executions.isPending && !executions.isError && executionRows.length === 0 && <p className="status">No automation executions are recorded.</p>}
      {executionRows.map((execution, index) => {
        const id = String(execution.id ?? '');
        const eligible = execution.status === 'failed' && Number(execution.attempt_count ?? 0) < 3;
        return <div className="role-lifecycle-row" key={id || index}>
          <p>{safeFields(execution).map(([key, value]) => `${key}: ${value}`).join(' · ')}</p>
          {eligible && <button className="secondary-button" disabled={!proofReady || retry.isPending} onClick={() => retry.mutate(id)}>Retry failed execution</button>}
        </div>;
      })}
      {retry.isError && <p role="alert" className="status error">{retry.error instanceof ApiError ? retry.error.message : 'The execution is not eligible for retry.'}</p>}
      {retry.isSuccess && <p role="status">A retry was queued. Its execution status will update after the scheduler processes it.</p>}
      <button className="text-button" disabled={executions.isFetching} onClick={() => void executions.refetch()}>Refresh executions</button>
    </section>
  </div>;
}

type NotificationRuleDraft = { enabled: boolean; email: boolean; after_minutes: string; repeat_minutes: string; delay_minutes: string };

function AdminNotificationRules() {
  const client = useQueryClient();
  const rules = useQuery({ queryKey: ['admin-notification-rules'], queryFn: () => api<PagePayload>(notificationRuleApi.rules) });
  const [proof, setProof] = useState({ current_password: '', mfa_code: '' });
  const [drafts, setDrafts] = useState<Record<string, NotificationRuleDraft>>({});
  const [reasons, setReasons] = useState<Record<string, string>>({});
  const [historyEvent, setHistoryEvent] = useState('');
  const history = useQuery({
    queryKey: ['admin-notification-history', historyEvent],
    enabled: Boolean(historyEvent),
    queryFn: () => api<PagePayload>(notificationRuleApi.history(historyEvent)),
  });
  const update = useMutation({
    mutationFn: ({ event, version, draft, reason }: { event: string; version: number; draft: NotificationRuleDraft; reason: string }) => api(notificationRuleApi.update(event), {
      method: 'PUT',
      body: JSON.stringify({
        expected_version: version, enabled: draft.enabled,
        channels: draft.email ? ['in_app', 'email'] : ['in_app'],
        after_minutes: Number(draft.after_minutes), repeat_minutes: Number(draft.repeat_minutes), delay_minutes: Number(draft.delay_minutes),
        current_password: proof.current_password, ...(proof.mfa_code ? { mfa_code: proof.mfa_code } : {}), reason: reason.trim(),
      }),
    }),
    onSuccess: () => {
      setProof({ current_password: '', mfa_code: '' }); setDrafts({}); setReasons({});
      void client.invalidateQueries({ queryKey: ['admin-notification-rules'] });
      if (historyEvent) void client.invalidateQueries({ queryKey: ['admin-notification-history', historyEvent] });
    },
  });
  const ruleRows = rows(rules.data?.data);
  const proofReady = proof.current_password.length > 0 && (!proof.mfa_code || /^\d{6}$/.test(proof.mfa_code));
  const draftFor = (rule: Row): NotificationRuleDraft => {
    const event = String(rule.event_key ?? '');
    return drafts[event] ?? {
      enabled: Boolean(rule.enabled), email: Array.isArray(rule.channels) && rule.channels.includes('email'),
      after_minutes: String(rule.after_minutes ?? 60), repeat_minutes: String(rule.repeat_minutes ?? 1440), delay_minutes: String(rule.delay_minutes ?? 0),
    };
  };

  return <div className="role-task-workspace">
    <section className="glass-card employee-action-form">
      <h2>Notification rules</h2>
      <p>In-app delivery stays enabled. Email delivery runs only when the server has a working mail configuration.</p>
      {rules.isPending && <p role="status">Loading notification rules…</p>}
      {rules.isError && <p role="alert" className="status error">Notification rules are unavailable for the active Admin workspace.</p>}
      {!rules.isPending && !rules.isError && ruleRows.length === 0 && <p className="status">No notification rules are configured.</p>}
      {ruleRows.map((rule, index) => {
        const event = String(rule.event_key ?? ''); const draft = draftFor(rule); const reason = reasons[event] ?? '';
        const currentEmail = Array.isArray(rule.channels) && rule.channels.includes('email');
        const changed = draft.enabled !== Boolean(rule.enabled) || draft.email !== currentEmail
          || draft.after_minutes !== String(rule.after_minutes ?? 60) || draft.repeat_minutes !== String(rule.repeat_minutes ?? 1440)
          || draft.delay_minutes !== String(rule.delay_minutes ?? 0);
        const setDraft = (values: Partial<NotificationRuleDraft>) => setDrafts({ ...drafts, [event]: { ...draft, ...values } });
        const validNumbers = [draft.after_minutes, draft.repeat_minutes].every((value) => /^\d+$/.test(value) && Number(value) >= 5 && Number(value) <= 10080)
          && /^\d+$/.test(draft.delay_minutes) && Number(draft.delay_minutes) >= 0 && Number(draft.delay_minutes) <= 10080;
        return <article className="role-lifecycle-row" key={event || index}>
          <h3>{event.replaceAll('.', ' ')}</h3><p>Version {String(rule.version ?? 0)} · updated {String(rule.updated_at_utc ?? 'not yet changed')}</p>
          <label className="notification-rule-toggle"><input type="checkbox" checked={draft.enabled} onChange={(e) => setDraft({ enabled: e.target.checked })} /> Enable this reminder</label>
          <label className="notification-rule-toggle"><input type="checkbox" checked={draft.email} onChange={(e) => setDraft({ email: e.target.checked })} /> Also send email</label>
          <label>First reminder after (minutes)<input type="number" min={5} max={10080} value={draft.after_minutes} onChange={(e) => setDraft({ after_minutes: e.target.value })} /></label>
          <label>Repeat after (minutes)<input type="number" min={5} max={10080} value={draft.repeat_minutes} onChange={(e) => setDraft({ repeat_minutes: e.target.value })} /></label>
          <label>Additional delivery delay (minutes)<input type="number" min={0} max={10080} value={draft.delay_minutes} onChange={(e) => setDraft({ delay_minutes: e.target.value })} /></label>
          <label>Change reason<textarea minLength={10} maxLength={500} value={reason} onChange={(e) => setReasons({ ...reasons, [event]: e.target.value })} /></label>
          <div className="role-action-row">
            <button className="secondary-button" disabled={!changed || !validNumbers || !proofReady || reason.trim().length < 10 || update.isPending}
              onClick={() => update.mutate({ event, version: Number(rule.version ?? 0), draft, reason })}>Save rule</button>
            <button className="text-button" disabled={history.isFetching} onClick={() => setHistoryEvent(event)}>View history</button>
          </div>
        </article>;
      })}
      <div className="role-form">
        <label>Current password<input type="password" autoComplete="current-password" value={proof.current_password} onChange={(e) => setProof({ ...proof, current_password: e.target.value })} /></label>
        <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof.mfa_code} onChange={(e) => setProof({ ...proof, mfa_code: e.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
      </div>
      {update.isError && <p role="alert" className="status error">{update.error instanceof ApiError ? update.error.message : 'Notification rule was not saved.'}</p>}
      {update.isSuccess && <p role="status">Notification rule saved with a new server version.</p>}
    </section>
    {historyEvent && <section className="glass-card employee-data-card">
      <h2>Rule history: {historyEvent}</h2>{history.isPending && <p role="status">Loading rule history…</p>}
      {history.isError && <p role="alert" className="status error">Rule history is unavailable.</p>}
      {rows(history.data?.data).map((record, index) => <div className="role-lifecycle-row" key={String(record.version ?? index)}><p>{safeFields(record).map(([key, value]) => `${key}: ${value}`).join(' · ')}</p></div>)}
    </section>}
  </div>;
}

type SetupEmployee = { id: number; name: string };

function OfficeGeofenceManager({ initialSetupEmployee, onSetupComplete }: {
  initialSetupEmployee?: SetupEmployee;
  onSetupComplete?: () => void;
} = {}) {
  const client = useQueryClient();
  const initialSetup = Boolean(initialSetupEmployee);
  const [officeSearch, setOfficeSearch] = useState('');
  const query = useQuery({ queryKey: ['admin-office-geofences', officeSearch], queryFn: () => api<PagePayload>(`${officeGeofenceApi.offices}&q=${encodeURIComponent(officeSearch.trim())}`) });
  const offices = rows(query.data?.data);
  const [selectedId, setSelectedId] = useState('');
  const [fields, setFields] = useState({ latitude: '', longitude: '', geofence_radius_meters: '', status: 'active' });
  const [proof, setProof] = useState({ current_password: '', mfa_code: '', change_reason: '' });
  const [newOffice, setNewOffice] = useState(() => initialSetup ? {
    code: 'EEV-NOIDA-001', name: 'Employment Express Verband LLP', address_line_1: 'C56A/25, C Block, Phase 2, Industrial Area',
    city: 'Noida', state: 'Uttar Pradesh', postal_code: '201309', country_code: 'IN', latitude: '', longitude: '',
    geofence_radius_meters: '100', current_password: '', mfa_code: '', change_reason: '',
  } : { code: '', name: '', address_line_1: '', city: '', state: '', postal_code: '', country_code: '', latitude: '', longitude: '', geofence_radius_meters: '', current_password: '', mfa_code: '', change_reason: '' });
  const [employeeId, setEmployeeId] = useState(initialSetupEmployee ? String(initialSetupEmployee.id) : '');
  const [assignmentOfficeId, setAssignmentOfficeId] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState(() => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16));
  const [assignmentLocation, setAssignmentLocation] = useState<{ latitude: number; longitude: number; accuracy_meters: number; captured_at: string } | null>(null);
  const [capturingLocation, setCapturingLocation] = useState(false);
  const [notice, setNotice] = useState('');
  const selected = offices.find((office) => String(office.id) === selectedId);
  const coordinateCount = [fields.latitude, fields.longitude, fields.geofence_radius_meters].filter((value) => value.trim() !== '').length;
  const valuesValid = coordinateCount === 0 || coordinateCount === 3;
  const employeeQuery = useQuery({ queryKey: ['admin-office-assignment-employees'], queryFn: () => api<PagePayload>(officeGeofenceApi.employees), enabled: !initialSetup });
  const employees = initialSetupEmployee ? [initialSetupEmployee as unknown as Row] : rows(employeeQuery.data?.data);
  const assignmentsQuery = useQuery({ queryKey: ['admin-office-assignments', employeeId], queryFn: () => api<PagePayload>(officeGeofenceApi.assignments(employeeId)), enabled: Boolean(employeeId) });
  const assignmentRows = rows(assignmentsQuery.data?.data);
  const selectedAssignmentOfficeId = assignmentOfficeId || (initialSetup ? String(offices.find((office) => office.status === 'active' && office.latitude != null && office.longitude != null && office.geofence_radius_meters != null)?.id ?? '') : '');
  const assignmentOffice = offices.find((office) => String(office.id) === selectedAssignmentOfficeId);
  const assignmentDistance = assignmentLocation && assignmentOffice?.latitude != null && assignmentOffice.longitude != null
    ? distanceMeters(assignmentLocation.latitude, assignmentLocation.longitude, Number(assignmentOffice.latitude), Number(assignmentOffice.longitude))
    : null;
  const refreshOffices = () => { void client.invalidateQueries({ queryKey: ['admin-office-geofences'] }); void client.invalidateQueries({ queryKey: ['role-panels'] }); };
  const captureCurrentLocation = (target: 'new' | 'selected' | 'assignment') => {
    if (!navigator.geolocation) { setNotice('This browser does not provide office geolocation. Enter coordinates manually.'); return; }
    if (target === 'assignment') setAssignmentLocation(null);
    setCapturingLocation(true);
    navigator.geolocation.getCurrentPosition((position) => {
      if (target === 'assignment' && position.coords.accuracy > 100) {
        setAssignmentLocation(null);
        setCapturingLocation(false);
        setNotice(`This reading is accurate only to ±${Math.round(position.coords.accuracy)} m. Setup needs 100 m accuracy or better. Enable Windows Location services or retry from a GPS-capable device; no assignment was submitted.`);
        return;
      }
      const coordinates = { latitude: position.coords.latitude.toFixed(7), longitude: position.coords.longitude.toFixed(7) };
      setAssignmentLocation({ latitude: position.coords.latitude, longitude: position.coords.longitude,
        accuracy_meters: position.coords.accuracy, captured_at: new Date(position.timestamp).toISOString() });
      if (target === 'new') setNewOffice((current) => ({ ...current, ...coordinates }));
      else if (target === 'selected') setFields((current) => ({ ...current, ...coordinates }));
      setCapturingLocation(false); setNotice(target === 'assignment'
        ? 'Fresh browser location captured. Save the assignment promptly so the server can verify the 100 m office boundary.'
        : 'Current browser coordinates captured. Verify the office pin before saving.');
    }, (error) => {
      setCapturingLocation(false);
      if (target === 'assignment') setAssignmentLocation(null);
      setNotice(error.code === error.PERMISSION_DENIED
        ? 'Location permission was denied. Allow location for this site in browser settings, then retry.'
        : error.code === error.POSITION_UNAVAILABLE
          ? 'The browser could not determine your location. Enable Windows Location services and retry.'
          : error.code === error.TIMEOUT
            ? 'Location request timed out after 15 seconds. Keep location services enabled and retry.'
            : 'Office coordinates could not be captured. Check browser location settings and retry.');
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
  };
  const create = useMutation({
    mutationFn: () => api<PagePayload>(officeGeofenceApi.create, { method: 'POST', body: JSON.stringify({
      code: newOffice.code.trim(), name: newOffice.name.trim(), address_line_1: newOffice.address_line_1.trim() || null,
      city: newOffice.city.trim() || null, state: newOffice.state.trim() || null, postal_code: newOffice.postal_code.trim() || null,
      country_code: newOffice.country_code.trim().toUpperCase(), status: 'active',
      latitude: newOffice.latitude.trim() === '' ? null : Number(newOffice.latitude),
      longitude: newOffice.longitude.trim() === '' ? null : Number(newOffice.longitude),
      geofence_radius_meters: newOffice.geofence_radius_meters.trim() === '' ? null : Number(newOffice.geofence_radius_meters),
      current_password: newOffice.current_password, mfa_code: newOffice.mfa_code || undefined,
      change_reason: newOffice.change_reason.trim(),
    }) }),
    onSuccess: (response) => {
      const office = response.data && typeof response.data === 'object' ? response.data as Row : null;
      if (!initialSetup) setNewOffice({ code: '', name: '', address_line_1: '', city: '', state: '', postal_code: '', country_code: '', latitude: '', longitude: '', geofence_radius_meters: '', current_password: '', mfa_code: '', change_reason: '' });
      else setNewOffice((current) => ({ ...current, current_password: '', mfa_code: '', change_reason: '' }));
      if (office?.id !== undefined) {
        selectOffice(office);
        setOfficeSearch(String(office.code ?? ''));
        if (initialSetup) setAssignmentOfficeId(String(office.id));
      }
      setNotice('Office created. Geofence settings and change reason were verified and audited by the server.'); refreshOffices();
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Office could not be created.'),
  });
  const save = useMutation({
    mutationFn: () => {
      if (!selected || !valuesValid) throw new Error('Choose an office and provide all three geofence values, or leave all three blank.');
      const numberOrNull = (value: string) => value.trim() === '' ? null : Number(value);
      return api(officeGeofenceApi.update(selectedId), { method: 'PATCH', body: JSON.stringify({
        latitude: numberOrNull(fields.latitude), longitude: numberOrNull(fields.longitude),
        geofence_radius_meters: numberOrNull(fields.geofence_radius_meters), status: fields.status,
        current_password: proof.current_password, mfa_code: proof.mfa_code || undefined,
        change_reason: proof.change_reason,
      }) });
    },
    onSuccess: () => {
      setProof({ current_password: '', mfa_code: '', change_reason: '' });
      setNotice('Office geofence change saved. The server recorded the reason and audit event.');
      refreshOffices();
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Geofence change was not saved.'),
  });
  function selectOffice(office: Row) {
    setSelectedId(String(office.id));
    setFields({ latitude: office.latitude == null ? '' : String(office.latitude), longitude: office.longitude == null ? '' : String(office.longitude), geofence_radius_meters: office.geofence_radius_meters == null ? '' : String(office.geofence_radius_meters), status: String(office.status ?? 'inactive') });
    setProof({ current_password: '', mfa_code: '', change_reason: '' });
    setNotice('');
  }
  const assignOffice = useMutation({
    mutationFn: () => {
      if (!employeeId || !selectedAssignmentOfficeId || !effectiveFrom) throw new Error('Choose an employee, office and effective start.');
      if (initialSetup && assignmentLocation === null) throw new Error('Capture a fresh current location before completing setup.');
      return api<{ setup_complete?: boolean }>(officeGeofenceApi.assign(employeeId), { method: 'POST', body: JSON.stringify({
        office_id: Number(selectedAssignmentOfficeId),
        ...(!initialSetup ? { effective_from_utc: new Date(effectiveFrom).toISOString().replace(/\.\d{3}Z$/, '+00:00') } : {}),
        ...(initialSetup ? { location: assignmentLocation } : {}),
      }) });
    },
    onSuccess: (response) => {
      setNotice(initialSetup ? 'Office geofence and effective assignment verified. Opening the Admin workspace…' : 'Effective-dated office assignment saved. Employee location checks resolve the server-side assignment.');
      void client.invalidateQueries({ queryKey: ['admin-office-assignments', employeeId] }); void client.invalidateQueries({ queryKey: ['role-panels'] });
      if (initialSetup && response.setup_complete) onSetupComplete?.();
    },
    onError: (error) => {
      if (initialSetup && assignmentLocation && assignmentOffice && assignmentDistance !== null
        && error instanceof ApiError && error.message.includes('cannot be verified inside')) {
        const radius = Number(assignmentOffice.geofence_radius_meters);
        setNotice(`Location check failed: the measured point is about ${Math.round(assignmentDistance)} m from this office pin, outside its ${radius} m boundary. Verify the saved office coordinates or retry while at the office. The server rejected the assignment.`);
        return;
      }
      setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Office assignment was not saved.');
    },
  });
  const cancelAssignment = useMutation({
    mutationFn: (assignmentId: string) => api(officeGeofenceApi.cancelAssignment(employeeId, assignmentId), { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: () => { setNotice('Future office assignment cancelled. Historical assignment records were retained.'); void client.invalidateQueries({ queryKey: ['admin-office-assignments', employeeId] }); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Assignment could not be cancelled.'),
  });
  const preview = (latitude: string, longitude: string, radius: string) => {
    const valid = latitude.trim() !== '' && longitude.trim() !== '' && radius.trim() !== ''
      && Number.isFinite(Number(latitude)) && Number(latitude) >= -90 && Number(latitude) <= 90
      && Number.isFinite(Number(longitude)) && Number(longitude) >= -180 && Number(longitude) <= 180
      && Number.isInteger(Number(radius)) && Number(radius) >= 1 && Number(radius) <= 5000;
    return <div className="geofence-preview" aria-label="Geofence preview">
      {valid ? <><svg viewBox="0 0 120 120" role="img" aria-label={`Circular geofence preview with ${radius} meter radius`}><circle cx="60" cy="60" r="48" className="geofence-preview-radius" /><circle cx="60" cy="60" r="5" className="geofence-preview-pin" /><path d="M60 12v12M60 96v12M12 60h12M96 60h12" className="geofence-preview-axis" /></svg>
        <p><strong>{radius} m radius</strong><br />{Number(latitude).toFixed(6)}, {Number(longitude).toFixed(6)}</p></>
        : <p>Enter valid coordinates and a radius to preview the configured circular boundary.</p>}
      <small>Schematic radius preview; login distance is calculated by Laravel.</small>
    </div>;
  };
  return <section className="glass-card employee-data-card">
    <h2>{initialSetup ? 'Secure organization setup' : 'Admin-only office geofencing'}</h2>
    {initialSetup && <p>This restricted setup session can only create the first office and assign it to your own Admin account. Capture your live office location in this browser; all other workspace APIs remain locked until the server verifies that assignment.</p>}
    {initialSetup && <p className="setup-step-hint"><strong>Step 1:</strong> Capture this office’s coordinates, create the 100 m geofence, then verify your own office assignment below. The Admin dashboard opens after the server accepts both steps.</p>}
    <p>Coordinates, radius and office status require a fresh password, MFA when enabled, and an audited reason. The API rechecks Admin workspace and permission on every save.</p>
    {query.isPending && <p role="status">Loading authorized office records…</p>}
    {query.isError && <p role="alert" className="status error">Office settings are unavailable in this workspace.</p>}
    {query.isError && <button className="secondary-button" onClick={() => void query.refetch()}>Retry</button>}
    <details className="role-lifecycle-row" open={offices.length === 0}>
      <summary>Create an office location</summary>
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); create.mutate(); }}>
        <label>Office code<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value={newOffice.code} onChange={(event) => setNewOffice({ ...newOffice, code: event.target.value })} /></label>
        <label>Office name<input required maxLength={120} value={newOffice.name} onChange={(event) => setNewOffice({ ...newOffice, name: event.target.value })} /></label>
        <label>Address<input maxLength={255} value={newOffice.address_line_1} onChange={(event) => setNewOffice({ ...newOffice, address_line_1: event.target.value })} /></label>
        <label>City<input maxLength={120} value={newOffice.city} onChange={(event) => setNewOffice({ ...newOffice, city: event.target.value })} /></label>
        <label>State<input maxLength={120} value={newOffice.state} onChange={(event) => setNewOffice({ ...newOffice, state: event.target.value })} /></label>
        <label>Postal code<input maxLength={20} value={newOffice.postal_code} onChange={(event) => setNewOffice({ ...newOffice, postal_code: event.target.value })} /></label>
        <label>Country code<input required minLength={2} maxLength={2} pattern="[A-Za-z]{2}" value={newOffice.country_code} onChange={(event) => setNewOffice({ ...newOffice, country_code: event.target.value.toUpperCase() })} /></label>
        {initialSetup && <p className="setup-step-hint">Click <strong>Capture current office coordinates</strong> while you are at the office. It fills latitude and longitude; keep the radius at 100 m unless your company requires a different boundary.</p>}
        <button type="button" className="secondary-button" disabled={capturingLocation} onClick={() => captureCurrentLocation('new')}>{capturingLocation ? 'Capturing location…' : 'Capture current office coordinates'}</button>
        <label>Latitude<input type="number" inputMode="decimal" step="any" min="-90" max="90" value={newOffice.latitude} onChange={(event) => setNewOffice({ ...newOffice, latitude: event.target.value })} /></label>
        <label>Longitude<input type="number" inputMode="decimal" step="any" min="-180" max="180" value={newOffice.longitude} onChange={(event) => setNewOffice({ ...newOffice, longitude: event.target.value })} /></label>
        <label>Permitted radius (meters)<input type="number" min="1" max="5000" step="1" value={newOffice.geofence_radius_meters} onChange={(event) => setNewOffice({ ...newOffice, geofence_radius_meters: event.target.value })} /></label>
        {preview(newOffice.latitude, newOffice.longitude, newOffice.geofence_radius_meters)}
        <label>{initialSetup ? 'Confirm your current Admin password' : 'Current password'}<input type="password" autoComplete="current-password" required value={newOffice.current_password} onChange={(event) => setNewOffice({ ...newOffice, current_password: event.target.value })} /></label>
        <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={newOffice.mfa_code} onChange={(event) => setNewOffice({ ...newOffice, mfa_code: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
        <label>{initialSetup ? 'Reason for setup (at least 10 characters)' : 'Reason for change'}<textarea required minLength={10} maxLength={500} value={newOffice.change_reason} onChange={(event) => setNewOffice({ ...newOffice, change_reason: event.target.value })} /></label>
        {initialSetup && <p className="setup-step-hint">For example: <strong>Initial office geofence setup</strong>. Enter the reason above; the server saves it in audit history.</p>}
        {initialSetup && <p>Business timezone: Asia/Kolkata.</p>}
        <button type="submit" disabled={create.isPending || (initialSetup && ([newOffice.latitude, newOffice.longitude, newOffice.geofence_radius_meters].some((value) => !value.trim()))) }>{create.isPending ? 'Creating…' : 'Create office and protected geofence'}</button>
      </form>
    </details>
    {!initialSetup && <label className="employee-filter">Search office code or name<input type="search" maxLength={100} value={officeSearch} onChange={(event) => setOfficeSearch(event.target.value)} /></label>}
    {!initialSetup && offices.length > 0 && <div className="employee-actions" aria-label="Office records">{offices.map((office) => <button type="button" className="secondary-button" key={String(office.id)} aria-pressed={selectedId === String(office.id)} onClick={() => selectOffice(office)}>{String(office.name ?? office.code ?? `Office ${office.id}`)}</button>)}</div>}
    {!initialSetup && selected && <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); save.mutate(); }}>
      <h3>Configure {String(selected.name ?? selected.code ?? 'office')}</h3>
      <p>To clear a geofence, keep latitude, longitude and radius all empty. To configure one, enter all three values.</p>
      <label>Latitude<input type="number" inputMode="decimal" step="any" min="-90" max="90" value={fields.latitude} onChange={(event) => setFields({ ...fields, latitude: event.target.value })} /></label>
      <label>Longitude<input type="number" inputMode="decimal" step="any" min="-180" max="180" value={fields.longitude} onChange={(event) => setFields({ ...fields, longitude: event.target.value })} /></label>
      <label>Permitted radius (meters)<input type="number" min="1" max="5000" step="1" value={fields.geofence_radius_meters} onChange={(event) => setFields({ ...fields, geofence_radius_meters: event.target.value })} /></label>
      <button type="button" className="secondary-button" disabled={capturingLocation} onClick={() => captureCurrentLocation('selected')}>{capturingLocation ? 'Capturing location…' : 'Capture current office coordinates'}</button>
      {preview(fields.latitude, fields.longitude, fields.geofence_radius_meters)}
      <label>Office status<select value={fields.status} onChange={(event) => setFields({ ...fields, status: event.target.value })}><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
      <label>Current password<input type="password" autoComplete="current-password" value={proof.current_password} onChange={(event) => setProof({ ...proof, current_password: event.target.value })} required /></label>
      <label>MFA code, if enabled<input inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={proof.mfa_code} onChange={(event) => setProof({ ...proof, mfa_code: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></label>
      <label>Reason for change<input minLength={10} maxLength={500} value={proof.change_reason} onChange={(event) => setProof({ ...proof, change_reason: event.target.value })} required /></label>
      <button type="submit" disabled={save.isPending || !valuesValid || proof.change_reason.trim().length < 10}>{save.isPending ? 'Saving…' : 'Save protected geofence settings'}</button>
    </form>}
    <section className="role-lifecycle-row"><h3>Effective-dated employee office assignments</h3>
      <p>{initialSetup ? 'Only your own Admin employee identity is available in this setup flow.' : 'Only active offices with a saved geofence can be assigned. Future assignments take effect at their server-validated UTC start time.'}</p>
      {!initialSetup && employeeQuery.isPending && <p role="status">Loading employees within Admin scope…</p>}
      {!initialSetup && employeeQuery.isError && <p role="alert" className="status error">Employee directory could not be loaded.</p>}
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); assignOffice.mutate(); }}>
        {initialSetup ? <p><strong>Employee:</strong> {initialSetupEmployee?.name} (your account)</p> : <label>Employee<select required value={employeeId} onChange={(event) => { setEmployeeId(event.target.value); setEffectiveFrom(''); }}><option value="">Select employee</option>{employees.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)} · {String(employee.employee_number ?? '')}</option>)}</select></label>}
        <label>Office<select required value={selectedAssignmentOfficeId} onChange={(event) => setAssignmentOfficeId(event.target.value)}><option value="">Select configured office</option>{offices.filter((office) => office.status === 'active' && office.latitude != null && office.longitude != null && office.geofence_radius_meters != null).map((office) => <option key={String(office.id)} value={String(office.id)}>{String(office.name ?? office.code ?? office.id)}</option>)}</select></label>
        {initialSetup ? <p className="setup-step-hint"><strong>Step 2:</strong> After creating the office, select it here, click <strong>Use Current Location to verify office assignment</strong>, then click <strong>Assign office</strong>. Choose Allow if the browser asks for your location.</p> : <label>Effective from (your local time)<input required type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} /></label>}
        {initialSetup && <button type="button" className="secondary-button" disabled={capturingLocation} onClick={() => captureCurrentLocation('assignment')}>{capturingLocation ? 'Verifying…' : 'Use Current Location to verify office assignment'}</button>}
        {initialSetup && assignmentLocation && <p role="status">Fresh browser location captured (accuracy ±{Math.round(assignmentLocation.accuracy_meters)} m){assignmentDistance !== null ? `; about ${Math.round(assignmentDistance)} m from the saved office pin.` : '.'} Save the assignment promptly.</p>}
        <button type="submit" disabled={assignOffice.isPending || !employeeId || !selectedAssignmentOfficeId || !effectiveFrom || (initialSetup && !assignmentLocation)}>{assignOffice.isPending ? 'Saving…' : 'Assign office'}</button>
      </form>
      {employeeId && <>{assignmentsQuery.isPending && <p role="status">Loading assignment history…</p>}{assignmentsQuery.isError && <p role="alert" className="status error">Office assignment history is unavailable.</p>}
        {assignmentRows.map((assignment) => <div className="role-lifecycle-row" key={String(assignment.id)}><p>{String(offices.find((office) => String(office.id) === String(assignment.office_id))?.name ?? `Office ${assignment.office_id}`)} · {String(assignment.status)} · from {String(assignment.effective_from_utc)} · to {String(assignment.effective_to_utc ?? 'open')}</p>
          {assignment.status === 'scheduled' && <button type="button" className="secondary-button" disabled={cancelAssignment.isPending} onClick={() => cancelAssignment.mutate(String(assignment.id))}>Cancel future assignment</button>}</div>)}
      </>}
    </section>
    {!initialSetup && !query.isPending && !query.isError && offices.length === 0 && <p className="status">No office records are available.</p>}
    {notice && <p role={save.isError || create.isError || assignOffice.isError || cancelAssignment.isError ? 'alert' : 'status'}
      className={save.isError || create.isError || assignOffice.isError || cancelAssignment.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

export function InitialOrganizationSetup({ employee, onSetupComplete }: {
  employee: SetupEmployee;
  onSetupComplete: () => void;
}) {
  return <div className="auth-app organization-setup-app"><main className="organization-setup-shell">
    <header className="organization-setup-header"><span className="brand-mark" aria-hidden="true">E</span><div><p className="hero-kicker">Secure first-time setup</p><h1>Welcome, {employee.name}</h1><p>Configure the company office boundary to unlock your Admin workspace.</p></div></header>
    <OfficeGeofenceManager initialSetupEmployee={employee} onSetupComplete={onSetupComplete} />
  </main></div>;
}

function TeamLeadershipManager() {
  const client = useQueryClient();
  const teamsQuery = useQuery({ queryKey: ['admin-leadership-teams'], queryFn: () => api<PagePayload>(teamLeadershipApi.teams) });
  const teams = rows(teamsQuery.data?.data);
  const [teamId, setTeamId] = useState('');
  const [employeeId, setEmployeeId] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [notice, setNotice] = useState('');
  const membersQuery = useQuery({ queryKey: ['admin-leadership-members', teamId], queryFn: () => api<PagePayload>(teamLeadershipApi.members(teamId)), enabled: Boolean(teamId) });
  const currentQuery = useQuery({ queryKey: ['admin-team-leader', teamId], queryFn: () => api<PagePayload>(teamLeadershipApi.current(teamId)), enabled: Boolean(teamId) });
  const historyQuery = useQuery({ queryKey: ['admin-team-leadership-history', teamId], queryFn: () => api<PagePayload>(teamLeadershipApi.history(teamId)), enabled: Boolean(teamId) });
  const currentValue = currentQuery.data?.data;
  const current = currentValue && typeof currentValue === 'object' ? currentValue as Row : null;
  const members = rows(membersQuery.data?.data);
  const history = rows(historyQuery.data?.data);
  const invalidate = () => {
    void client.invalidateQueries({ queryKey: ['admin-team-leader', teamId] });
    void client.invalidateQueries({ queryKey: ['admin-team-leadership-history', teamId] });
    void client.invalidateQueries({ queryKey: ['admin-leadership-members', teamId] });
    void client.invalidateQueries({ queryKey: ['role-panels'] });
  };
  const assign = useMutation({
    mutationFn: () => {
      if (!teamId || !employeeId) throw new Error('Select an active team member.');
      if (effectiveFrom && effectiveTo && new Date(effectiveTo) <= new Date(effectiveFrom)) throw new Error('Effective end must be later than effective start.');
      const payload: Row = { employee_id: Number(employeeId) };
      if (effectiveFrom) payload.effective_from = new Date(effectiveFrom).toISOString();
      if (effectiveTo) payload.effective_to = new Date(effectiveTo).toISOString();
      return api(teamLeadershipApi.assign(teamId), { method: 'POST', body: JSON.stringify(payload) });
    },
    onSuccess: () => { setNotice('Leadership assignment recorded. The server validated eligibility and effective dates.'); setEmployeeId(''); invalidate(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Leadership assignment was not saved.'),
  });
  const remove = useMutation({
    mutationFn: (assignmentId: string) => api(teamLeadershipApi.remove(teamId, assignmentId), { method: 'POST', body: JSON.stringify({}) }),
    onSuccess: () => { setNotice('Leadership ended by the server; historical assignment remains available.'); invalidate(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Leadership assignment was not removed.'),
  });
  return <section className="glass-card employee-data-card">
    <h2>Team leadership assignments</h2>
    <p>Choose an active team. Only current team members are offered; the server remains authoritative for permissions, eligibility and overlapping effective periods.</p>
    <div className="role-form">
      <label>Active team<select value={teamId} onChange={(event) => { setTeamId(event.target.value); setEmployeeId(''); setNotice(''); }}><option value="">Select team</option>{teams.map((team) => <option key={String(team.id)} value={String(team.id)}>{String(team.name ?? team.code ?? team.id)}</option>)}</select></label>
      {teamId && <>
        <label>Eligible active team member<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}><option value="">Select employee</option>{members.map((member) => <option key={String(member.employee_id)} value={String(member.employee_id)}>Employee #{String(member.employee_id)}</option>)}</select></label>
        <label>Effective from (optional; browser local time)<input type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} /></label>
        <label>Effective to (optional; browser local time)<input type="datetime-local" min={effectiveFrom || undefined} value={effectiveTo} onChange={(event) => setEffectiveTo(event.target.value)} /></label>
        <button className="secondary-button" type="button" disabled={!employeeId || assign.isPending} onClick={() => assign.mutate()}>{assign.isPending ? 'Saving…' : 'Assign team leader'}</button>
      </>}
    </div>
    {teamsQuery.isPending && <p role="status">Loading teams…</p>}
    {teamsQuery.isError && <p role="alert" className="status error">Team list unavailable.</p>}
    {teamId && membersQuery.isPending && <p role="status">Loading active team members…</p>}
    {teamId && membersQuery.isError && <p role="alert" className="status error">Team members are unavailable for this workspace.</p>}
    {teamId && !membersQuery.isPending && !membersQuery.isError && members.length === 0 && <p className="status">No active team members are available.</p>}
    {teamId && currentQuery.isPending && <p role="status">Loading current team leader…</p>}
    {teamId && currentQuery.isError && <p role="alert" className="status error">Current leadership cannot be viewed in this scope.</p>}
    {current && <div className="role-lifecycle-row"><p>Current leader: Employee #{String(current.employee_id)} · effective {String(current.effective_from)} – {String(current.effective_to ?? 'open')}</p><button className="text-button" type="button" disabled={remove.isPending} onClick={() => remove.mutate(String(current.id))}>End assignment</button></div>}
    {teamId && historyQuery.isError && <p role="alert" className="status error">Leadership history unavailable.</p>}
    {history.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Employee</th><th>Status</th><th>Effective period</th><th>Ended</th></tr></thead><tbody>{history.map((entry) => <tr key={String(entry.id)}><td>#{String(entry.employee_id)}</td><td>{String(entry.status ?? '—')}</td><td>{String(entry.effective_from)} – {String(entry.effective_to ?? 'open')}</td><td>{String(entry.termination_reason ?? entry.cancellation_reason ?? '—')}</td></tr>)}</tbody></table></div>}
    {notice && <p role={assign.isError || remove.isError ? 'alert' : 'status'} className={assign.isError || remove.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function TeamMembershipManager() {
  const client = useQueryClient();
  const teamsQuery = useQuery({ queryKey: ['admin-membership-teams'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?status=active&per_page=100') });
  const employeesQuery = useQuery({ queryKey: ['admin-membership-employees'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100') });
  const [teamId, setTeamId] = useState('');
  const [employeeId, setEmployeeId] = useState('');
  const [membershipType, setMembershipType] = useState<'primary' | 'secondary'>('primary');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [notice, setNotice] = useState('');
  const teams = rows(teamsQuery.data?.data);
  const employees = rows(employeesQuery.data?.data);
  const historyQuery = useQuery({ queryKey: ['admin-team-history', employeeId], queryFn: () => api<PagePayload>(teamMembershipApi.history(employeeId)), enabled: Boolean(employeeId) });
  const history = rows(historyQuery.data?.data);
  const assign = useMutation({
    mutationFn: () => {
      if (!teamId || !employeeId || !effectiveFrom) throw new Error('Choose an active employee, team and effective start.');
      if (effectiveTo && new Date(effectiveTo) <= new Date(effectiveFrom)) throw new Error('Effective end must be later than effective start.');
      return api(teamMembershipApi.assign(teamId), { method: 'POST', body: JSON.stringify({
        employee_id: Number(employeeId), membership_type: membershipType,
        effective_from: new Date(effectiveFrom).toISOString(), effective_to: effectiveTo ? new Date(effectiveTo).toISOString() : null,
      }) });
    },
    onSuccess: () => {
      setNotice(membershipType === 'primary' ? 'Primary team assignment saved. Any replaced primary membership remains in history.' : 'Secondary team assignment saved.');
      void client.invalidateQueries({ queryKey: ['admin-team-history', employeeId] });
      void client.invalidateQueries({ queryKey: ['admin-leadership-members', teamId] });
      void client.invalidateQueries({ queryKey: ['role-panels'] });
    },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : error instanceof Error ? error.message : 'Team assignment was not saved.'),
  });
  return <section className="glass-card employee-data-card">
    <h2>Effective-dated team membership</h2>
    <p>Primary changes are handled transactionally by the server; department compatibility, overlap rules and team-leader reconciliation remain server-enforced.</p>
    <form className="role-form" onSubmit={(event) => { event.preventDefault(); assign.mutate(); }}>
      <label>Active employee<select required value={employeeId} onChange={(event) => { setEmployeeId(event.target.value); setNotice(''); }}><option value="">Select employee</option>{employees.map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.full_name ?? employee.name ?? employee.employee_number ?? employee.id)} · #{String(employee.employee_number ?? employee.id)}</option>)}</select></label>
      <label>Active team<select required value={teamId} onChange={(event) => setTeamId(event.target.value)}><option value="">Select team</option>{teams.map((team) => <option key={String(team.id)} value={String(team.id)}>{String(team.name ?? team.code ?? team.id)}</option>)}</select></label>
      <label>Membership type<select value={membershipType} onChange={(event) => setMembershipType(event.target.value as 'primary' | 'secondary')}><option value="primary">Primary (replaces prior primary at effective date)</option><option value="secondary">Secondary</option></select></label>
      <label>Effective from (browser local time)<input type="datetime-local" value={effectiveFrom} onChange={(event) => setEffectiveFrom(event.target.value)} required /></label>
      <label>Effective to (optional)<input type="datetime-local" min={effectiveFrom || undefined} value={effectiveTo} onChange={(event) => setEffectiveTo(event.target.value)} /></label>
      <button className="secondary-button" type="submit" disabled={assign.isPending || !teamId || !employeeId || !effectiveFrom}>{assign.isPending ? 'Saving…' : 'Save team membership'}</button>
    </form>
    {teamsQuery.isError && <p role="alert" className="status error">Team catalog is unavailable.</p>}
    {employeesQuery.isError && <p role="alert" className="status error">Employee directory is unavailable in this workspace.</p>}
    {employeeId && historyQuery.isPending && <p role="status">Loading employee team history…</p>}
    {employeeId && historyQuery.isError && <p role="alert" className="status error">Team history is unavailable.</p>}
    {history.length > 0 && <div className="employee-table-wrap"><table><thead><tr><th>Team</th><th>Type</th><th>Status</th><th>Effective period</th></tr></thead><tbody>{history.map((entry) => <tr key={String(entry.id)}><td>#{String(entry.team_id)}</td><td>{String(entry.membership_type)}</td><td>{String(entry.status)}</td><td>{String(entry.effective_from)} – {String(entry.effective_to ?? 'open')}</td></tr>)}</tbody></table></div>}
    {notice && <p role={assign.isError ? 'alert' : 'status'} className={assign.isError ? 'status error' : 'status'}>{notice}</p>}
  </section>;
}

function ShiftScheduleManager() {
  const client = useQueryClient();
  const shiftsQuery = useQuery({ queryKey: ['admin-shifts'], queryFn: () => api<PagePayload>(shiftScheduleApi.shifts) });
  const schedulesQuery = useQuery({ queryKey: ['admin-work-schedules'], queryFn: () => api<PagePayload>(shiftScheduleApi.schedules) });
  const employeesQuery = useQuery({ queryKey: ['admin-shift-employees'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100') });
  const departmentsQuery = useQuery({ queryKey: ['admin-shift-departments'], queryFn: () => api<PagePayload>('/api/v1/organization/departments?status=active&per_page=100') });
  const teamsQuery = useQuery({ queryKey: ['admin-shift-teams'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?status=active&per_page=100') });
  const shifts = rows(shiftsQuery.data?.data);
  const schedules = rows(schedulesQuery.data?.data);
  const employees = rows(employeesQuery.data?.data);
  const departments = rows(departmentsQuery.data?.data);
  const teams = rows(teamsQuery.data?.data);
  const [shift, setShift] = useState({ code: '', version: '1', name: '', start_time: '09:00', end_time: '18:00', break_duration_minutes: '60', arrival_grace_minutes: '0', departure_grace_minutes: '0' });
  const [schedule, setSchedule] = useState({ code: '', version: '1', name: '', timezone: 'Asia/Kolkata', department_id: '', team_id: '' });
  const [selectedScheduleId, setSelectedScheduleId] = useState('');
  const selectedSchedule = schedules.find((item) => String(item.id) === selectedScheduleId);
  const [day, setDay] = useState({ day_of_week: '1', is_weekly_off: 'false', shift_id: '' });
  const [assignment, setAssignment] = useState({ employee_id: '', schedule_id: '', effective_from: '', effective_to: '' });
  const [notice, setNotice] = useState('');
  const refresh = () => {
    void client.invalidateQueries({ queryKey: ['admin-shifts'] });
    void client.invalidateQueries({ queryKey: ['admin-work-schedules'] });
    void client.invalidateQueries({ queryKey: ['role-panels'] });
  };
  const createShift = useMutation({
    mutationFn: () => api(shiftScheduleApi.createShift, { method: 'POST', body: JSON.stringify({ ...shift, version: Number(shift.version), break_duration_minutes: Number(shift.break_duration_minutes), arrival_grace_minutes: Number(shift.arrival_grace_minutes), departure_grace_minutes: Number(shift.departure_grace_minutes) }) }),
    onSuccess: () => { setNotice('Shift draft created. Publish it after reviewing its timing.'); setShift({ ...shift, code: '', name: '' }); refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Shift draft was not created.'),
  });
  const publishShift = useMutation({ mutationFn: (id: string) => api(shiftScheduleApi.publishShift(id), { method: 'POST', body: '{}' }), onSuccess: () => { setNotice('Shift version published. Published versions are immutable.'); refresh(); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Shift was not published.') });
  const archiveShift = useMutation({ mutationFn: (id: string) => api(shiftScheduleApi.archiveShift(id), { method: 'POST', body: '{}' }), onSuccess: () => { setNotice('Shift archived; history is preserved.'); refresh(); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Shift was not archived.') });
  const createSchedule = useMutation({
    mutationFn: () => api(shiftScheduleApi.createSchedule, { method: 'POST', body: JSON.stringify({ ...schedule, version: Number(schedule.version), department_id: schedule.department_id ? Number(schedule.department_id) : null, team_id: schedule.team_id ? Number(schedule.team_id) : null }) }),
    onSuccess: () => { setNotice('Weekly schedule draft created. Configure each weekday before publishing.'); setSchedule({ ...schedule, code: '', name: '' }); refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Schedule draft was not created.'),
  });
  const setScheduleDay = useMutation({
    mutationFn: () => api(shiftScheduleApi.setDay(selectedScheduleId, day.day_of_week), { method: 'PUT', body: JSON.stringify({ is_weekly_off: day.is_weekly_off === 'true', shift_id: day.is_weekly_off === 'true' ? null : Number(day.shift_id) }) }),
    onSuccess: () => { setNotice('Schedule day saved.'); refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Schedule day was not saved.'),
  });
  const publishSchedule = useMutation({ mutationFn: (id: string) => api(shiftScheduleApi.publishSchedule(id), { method: 'POST', body: '{}' }), onSuccess: () => { setNotice('Weekly schedule published. Published schedules are immutable.'); refresh(); }, onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Schedule was not published.') });
  const assignEmployee = useMutation({
    mutationFn: () => api(shiftScheduleApi.assignEmployee(assignment.employee_id), { method: 'POST', body: JSON.stringify({ weekly_work_schedule_id: Number(assignment.schedule_id), effective_from: assignment.effective_from, effective_to: assignment.effective_to || null }) }),
    onSuccess: () => { setNotice('Effective-dated employee schedule assignment created.'); setAssignment({ employee_id: '', schedule_id: '', effective_from: '', effective_to: '' }); refresh(); },
    onError: (error) => setNotice(error instanceof ApiError ? error.message : 'Schedule assignment was not created.'),
  });
  return <div className="employee-module">
    <section className="glass-card employee-data-card"><h2>Shift catalogue</h2>
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); createShift.mutate(); }}>
        <h3>Create versioned shift draft</h3>
        <div className="employee-action-form">
          <label>Code<input maxLength={32} value={shift.code} onChange={(event) => setShift({ ...shift, code: event.target.value })} required /></label>
          <label>Version<input type="number" min="1" max="65535" value={shift.version} onChange={(event) => setShift({ ...shift, version: event.target.value })} required /></label>
          <label>Name<input maxLength={120} value={shift.name} onChange={(event) => setShift({ ...shift, name: event.target.value })} required /></label>
          <label>Start time<input type="time" value={shift.start_time} onChange={(event) => setShift({ ...shift, start_time: event.target.value })} required /></label>
          <label>End time<input type="time" value={shift.end_time} onChange={(event) => setShift({ ...shift, end_time: event.target.value })} required /></label>
          <label>Break minutes<input type="number" min="0" max="1439" value={shift.break_duration_minutes} onChange={(event) => setShift({ ...shift, break_duration_minutes: event.target.value })} required /></label>
          <label>Arrival grace minutes<input type="number" min="0" max="240" value={shift.arrival_grace_minutes} onChange={(event) => setShift({ ...shift, arrival_grace_minutes: event.target.value })} required /></label>
          <label>Departure grace minutes<input type="number" min="0" max="240" value={shift.departure_grace_minutes} onChange={(event) => setShift({ ...shift, departure_grace_minutes: event.target.value })} required /></label>
          <button type="submit" disabled={createShift.isPending}>{createShift.isPending ? 'Creating…' : 'Create shift draft'}</button>
        </div>
      </form>
      {shiftsQuery.isPending ? <p role="status">Loading shifts…</p> : shiftsQuery.isError ? <p role="alert" className="status error">Shift catalogue unavailable.</p> : shifts.length === 0 ? <p className="status">No shifts returned.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Shift</th><th>Timing</th><th>Status</th><th>Actions</th></tr></thead><tbody>{shifts.map((item) => <tr key={String(item.id)}><td>{String(item.code ?? item.name ?? item.id)} · v{String(item.version ?? '—')}</td><td>{String(item.start_time ?? '—')}–{String(item.end_time ?? '—')}, break {String(item.break_duration_minutes ?? '—')} min</td><td>{String(item.status ?? '—')}</td><td><div className="employee-actions">{item.status === 'draft' && <button type="button" onClick={() => publishShift.mutate(String(item.id))} disabled={publishShift.isPending}>Publish</button>}{item.status !== 'archived' && <button type="button" onClick={() => archiveShift.mutate(String(item.id))} disabled={archiveShift.isPending}>Archive</button>}</div></td></tr>)}</tbody></table></div>}
    </section>
    <section className="glass-card employee-data-card"><h2>Weekly work schedules</h2>
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); createSchedule.mutate(); }}>
        <h3>Create weekly schedule draft</h3>
        <div className="employee-action-form">
          <label>Code<input maxLength={32} value={schedule.code} onChange={(event) => setSchedule({ ...schedule, code: event.target.value })} required /></label>
          <label>Version<input type="number" min="1" max="65535" value={schedule.version} onChange={(event) => setSchedule({ ...schedule, version: event.target.value })} required /></label>
          <label>Name<input maxLength={120} value={schedule.name} onChange={(event) => setSchedule({ ...schedule, name: event.target.value })} required /></label>
          <label>Timezone (IANA)<input value={schedule.timezone} onChange={(event) => setSchedule({ ...schedule, timezone: event.target.value })} required /></label>
          <label>Department<select value={schedule.department_id} onChange={(event) => setSchedule({ ...schedule, department_id: event.target.value, team_id: '' })}><option value="">All permitted scope</option>{departments.map((item) => <option key={String(item.id)} value={String(item.id)}>{String(item.name ?? item.code ?? item.id)}</option>)}</select></label>
          <label>Team<select disabled={!schedule.department_id} value={schedule.team_id} onChange={(event) => setSchedule({ ...schedule, team_id: event.target.value })}><option value="">{schedule.department_id ? 'Department-wide' : 'Choose department first'}</option>{teams.filter((item) => schedule.department_id && String(item.department_id) === schedule.department_id).map((item) => <option key={String(item.id)} value={String(item.id)}>{String(item.name ?? item.code ?? item.id)}</option>)}</select></label>
          <button type="submit" disabled={createSchedule.isPending}>{createSchedule.isPending ? 'Creating…' : 'Create schedule draft'}</button>
        </div>
      </form>
      {schedulesQuery.isPending ? <p role="status">Loading work schedules…</p> : schedulesQuery.isError ? <p role="alert" className="status error">Work schedules unavailable.</p> : schedules.length === 0 ? <p className="status">No schedules returned.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Schedule</th><th>Scope</th><th>Week plan</th><th>Status</th><th>Actions</th></tr></thead><tbody>{schedules.map((item) => <tr key={String(item.id)}><td>{String(item.code ?? item.name ?? item.id)} · v{String(item.version ?? '—')} · {String(item.timezone ?? '—')}</td><td>{String(item.team_id ? `Team ${item.team_id}` : item.department_id ? `Department ${item.department_id}` : 'Global')}</td><td>{Array.isArray(item.days) ? item.days.map((entry) => { const weekday = entry && typeof entry === 'object' ? entry as Row : {}; const work = weekday.shift && typeof weekday.shift === 'object' ? weekday.shift as Row : {}; return `${String(weekday.weekday_name ?? weekday.day_of_week)}: ${weekday.is_weekly_off ? 'Off' : String(work.name ?? 'Shift missing')}`; }).join(' · ') || 'Not configured' : 'Not configured'}</td><td>{String(item.status ?? '—')}</td><td><div className="employee-actions">{item.status === 'draft' && <><button type="button" onClick={() => setSelectedScheduleId(String(item.id))}>Edit weekdays</button><button type="button" onClick={() => publishSchedule.mutate(String(item.id))} disabled={publishSchedule.isPending}>Publish</button></>}</div></td></tr>)}</tbody></table></div>}
      {selectedScheduleId && selectedSchedule?.status === 'draft' && <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); setScheduleDay.mutate(); }}>
        <h3>Set weekly day for schedule {selectedScheduleId}</h3>
        <div className="employee-action-form"><label>Weekday<select value={day.day_of_week} onChange={(event) => setDay({ ...day, day_of_week: event.target.value })}>{['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'].map((name, index) => <option key={name} value={String(index)}>{name}</option>)}</select></label>
          <label>Weekly off?<select value={day.is_weekly_off} onChange={(event) => setDay({ ...day, is_weekly_off: event.target.value, shift_id: '' })}><option value="false">Working day</option><option value="true">Weekly off</option></select></label>
          {day.is_weekly_off === 'false' && <label>Published shift<select value={day.shift_id} onChange={(event) => setDay({ ...day, shift_id: event.target.value })} required><option value="">Select shift</option>{shifts.filter((item) => item.status === 'published').map((item) => <option key={String(item.id)} value={String(item.id)}>{String(item.code ?? item.name ?? item.id)} · v{String(item.version)}</option>)}</select></label>}
          <button type="submit" disabled={setScheduleDay.isPending || (day.is_weekly_off === 'false' && !day.shift_id)}>{setScheduleDay.isPending ? 'Saving…' : 'Save weekday'}</button>
        </div>
      </form>}
      {selectedScheduleId && selectedSchedule && selectedSchedule.status !== 'draft' && <p className="status">Published schedules are immutable. Create a new version to change this weekly plan.</p>}
    </section>
    <section className="glass-card employee-data-card"><h2>Effective-dated employee assignments</h2>
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); assignEmployee.mutate(); }}>
        <label>Active employee<select value={assignment.employee_id} onChange={(event) => setAssignment({ ...assignment, employee_id: event.target.value })} required><option value="">Select employee</option>{employees.map((item) => <option key={String(item.id ?? item.employee_id)} value={String(item.id ?? item.employee_id)}>{String(item.full_name ?? item.name ?? item.employee_number ?? item.id)}</option>)}</select></label>
        <label>Published schedule<select value={assignment.schedule_id} onChange={(event) => setAssignment({ ...assignment, schedule_id: event.target.value })} required><option value="">Select schedule</option>{schedules.filter((item) => item.status === 'published').map((item) => <option key={String(item.id)} value={String(item.id)}>{String(item.name ?? item.code ?? item.id)} · v{String(item.version)}</option>)}</select></label>
        <label>Effective from<input type="date" value={assignment.effective_from} onChange={(event) => setAssignment({ ...assignment, effective_from: event.target.value })} required /></label>
        <label>Effective to (optional)<input type="date" min={assignment.effective_from || undefined} value={assignment.effective_to} onChange={(event) => setAssignment({ ...assignment, effective_to: event.target.value })} /></label>
        <button type="submit" disabled={assignEmployee.isPending || !assignment.employee_id || !assignment.schedule_id || !assignment.effective_from}>{assignEmployee.isPending ? 'Assigning…' : 'Assign schedule'}</button>
      </form>
      {employeesQuery.isError && <p role="alert" className="status error">Active employee list is unavailable.</p>}
      {departmentsQuery.isError && <p role="alert" className="status error">Department list unavailable; use only the global scope if permitted.</p>}
      {teamsQuery.isError && <p role="alert" className="status error">Team list unavailable; use only a permitted department-wide scope.</p>}
    </section>
    {notice && <p role={createShift.isError || publishShift.isError || archiveShift.isError || createSchedule.isError || setScheduleDay.isError || publishSchedule.isError || assignEmployee.isError ? 'alert' : 'status'} className={createShift.isError || publishShift.isError || archiveShift.isError || createSchedule.isError || setScheduleDay.isError || publishSchedule.isError || assignEmployee.isError ? 'status error' : 'status'}>{notice}</p>}
  </div>;
}

export function RoleWorkspacePage({ role, item }: { role: Role; item: Item }) {
  const panels = useMemo(() => roleWorkspacePanels(role, item.path), [role, item.path]);
  const visiblePanels = role === 'Admin' && ['/automations', '/settings', '/offices', '/shifts'].includes(item.path) ? [] : panels;
  const queries = useQueries({ queries: visiblePanels.map((panel) => ({ queryKey: ['role-panels', panel.endpoint], queryFn: () => api<PagePayload>(panel.endpoint) })) });
  return <div className="resource-page role-workspace-page"><div className="hero compact"><div><div className="hero-kicker">{role} workspace</div><h1>{item.label}</h1></div></div>
    {(role === 'HR' || role === 'Admin') && item.path === '/import' && <ImportPreview />}
    {(role === 'HR' || role === 'Admin') && item.path === '/employees' && <EmployeeProvisioning workspace={role} />}
    {(role === 'HR' || role === 'Admin') && item.path === '/policies' && <PolicyManagement />}
    {role === 'HR' && item.path === '/onboarding' && <OnboardingReviewQueue />}
    {role === 'HR' && item.path === '/onboarding' && <OnboardingDocumentReviewQueue />}
    {(role === 'HR' || role === 'Admin') && item.path === '/assets' && <AssetAssignments />}
    {role === 'HR' && item.path === '/exit' && <EmployeeExitManagement />}
    {(role === 'HR' || role === 'Admin') && item.path === '/attendance' && <AttendanceExportPanel />}
    {role === 'Admin' && item.path === '/automations' && <AutomationControlCentre />}
    {role === 'Admin' && item.path === '/settings' && <AdminNotificationRules />}
    {role === 'Admin' && item.path === '/offices' && <OfficeGeofenceManager />}
    {role === 'Admin' && item.path === '/shifts' && <ShiftScheduleManager />}
    {role === 'Admin' && item.path === '/organization' && <OrganizationStaffCatalog />}
    {role === 'Admin' && item.path === '/organization' && <TeamLeadershipManager />}
    {role === 'Admin' && item.path === '/organization' && <TeamMembershipManager />}
    {role === 'Admin' && item.path === '/devices' && <BiometricSyncPanel />}
    {(role === 'HR' || role === 'Admin') && item.path === '/attendance' && <BiometricSyncPanel compact />}
    {role === 'Manager' && item.path === '/finance' && <ManagerProjectFinance />}
    {(role === 'Manager' || role === 'Team Leader') && (item.path === '/tasks' || item.path === '/assignments') && <TaskManagement />}
    {role === 'Manager' && item.path === '/projects' && <ProjectManagement />}
    {role === 'Admin' && item.path === '/employees' && <EmployeeLifecycle />}
    {item.path === '/approvals' || item.path === '/tcr' || item.path === '/leave' || item.path === '/wfh' || item.path === '/overtime' || item.path === '/on-duty' ? <ApprovalQueue /> : null}
    {panels.length === 0 && item.path !== '/import' && item.path !== '/exit' && <section className="glass-card"><h2>{item.label}</h2><p className="status">No API contract is registered for this module in the current backend.</p></section>}
    <div className="role-panel-grid">{visiblePanels.map((panel, index) => <DataPanel key={panel.endpoint} panel={panel} data={queries[index]?.data} pending={queries[index]?.isPending ?? false} error={queries[index]?.isError ?? false} retry={() => void queries[index]?.refetch()} />)}</div>
  </div>;
}

export function RoleWorkspaceDashboard({ role, name, unread }: { role: Role; name: string; unread?: number }) {
  const query = useQuery({ queryKey: ['role-dashboard', role], queryFn: () => api<PagePayload>('/api/v1/dashboard'), refetchInterval: 15000, refetchIntervalInBackground: false });
  const payload = query.data?.data && typeof query.data.data === 'object' ? query.data.data as Record<string, unknown> : {};
  const sections = payload.sections && typeof payload.sections === 'object' ? Object.entries(payload.sections as Record<string, unknown>) : [];
  const sectionMap = Object.fromEntries(sections) as Record<string, unknown>;
  const readyData = (key: string): Record<string, unknown> | null => {
    const section = sectionMap[key];
    if (!section || typeof section !== 'object' || Array.isArray(section)) return null;
    const record = section as Record<string, unknown>;
    return record.status === 'ready' && record.data && typeof record.data === 'object' && !Array.isArray(record.data)
      ? record.data as Record<string, unknown> : null;
  };
  const countTotal = (value: unknown): number | null => {
    if (!value || typeof value !== 'object') return null;
    const entries = Array.isArray(value) ? value.map((entry) => typeof entry === 'object' && entry !== null ? (entry as Row).total : null) : Object.values(value);
    return entries.reduce<number>((total, entry) => total + (typeof entry === 'number' && Number.isFinite(entry) ? entry : 0), 0);
  };
  const workforceCounts = readyData('workforce')?.status_counts;
  const onboardingCounts = readyData('onboarding')?.status_counts;
  const onboardingPending = onboardingCounts && typeof onboardingCounts === 'object' && !Array.isArray(onboardingCounts)
    ? countTotal(Object.fromEntries(Object.entries(onboardingCounts).filter(([status]) => status !== 'approved')))
    : countTotal(onboardingCounts);
  const hrMetrics = [
    ['Total Employees', countTotal(workforceCounts)],
    ['Active Employees', workforceCounts && typeof workforceCounts === 'object' && !Array.isArray(workforceCounts) ? Number((workforceCounts as Row).active ?? 0) : null],
    ['Onboarding', onboardingPending],
    ['Leave Requests', countTotal(readyData('leave')?.status_counts)],
    ['Pending Approvals', typeof readyData('approvals')?.total === 'number' ? readyData('approvals')?.total as number : null],
  ] as const;
  const dashboardCard = (key: string) => {
    const value = sectionMap[key];
    if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
    return <DashboardSectionCard key={key} sectionKey={key} section={value as Record<string, unknown>} />;
  };
  if (role === 'HR') {
    const featured = ['workforce', 'attendance_trend', 'approvals', 'onboarding', 'leave', 'tcr', 'desktop_connectivity'];
    return <div className="role-dashboard role-dashboard-hr">
      <div className="hero hr-hero"><div><div className="hero-kicker">Human Resources</div><h1><span>HR</span> Dashboard</h1><p>Manage people, policies and workforce operations.</p></div>
        <svg className="hr-hero-art" viewBox="0 0 240 110" aria-hidden="true"><path d="M0 105h240M48 105V51l54-9v63M102 105V20l55-14v99M157 105V37l47 12v56" fill="none" stroke="currentColor" strokeWidth="2"/><path d="M116 38h30M116 55h30M116 72h30M61 69h29M61 84h29M169 57h23M169 74h23" fill="none" stroke="currentColor" strokeWidth="2"/></svg>
        {unread !== undefined && <div className="hero-date">{unread} unread notifications</div>}</div>
      {query.isPending && <p role="status">Loading HR dashboard…</p>}
      {query.isError && <div role="alert" className="glass-card status error">HR dashboard is unavailable. <button onClick={() => void query.refetch()}>Retry</button></div>}
      {query.data && <><div className="metrics five hr-kpis">{hrMetrics.map(([label, value]) => <div className="metric" key={label}><span>{label}</span><strong>{value === null ? '—' : new Intl.NumberFormat('en-IN').format(value)}</strong><small>{value === null ? 'Not available for this workspace' : 'From authorized records'}</small></div>)}</div>
        <div className="hr-dashboard-grid">{featured.map(dashboardCard)}<section className="glass-card hr-quick-actions"><h2>Quick Actions</h2><div>{[['Add Employee', '/employees'], ['Review Onboarding', '/onboarding'], ['Bulk Import', '/import'], ['Leave Management', '/leave'], ['Assign Assets', '/assets'], ['Performance', '/performance']].map(([label, path]) => <Link key={path} to={path}>{label}<span aria-hidden="true">→</span></Link>)}</div></section></div>
        <section className="glass-card hr-onboarding-banner"><div><h2>Employee Onboarding</h2><p>Review pending new joiners and their required documents and policies.</p></div><Link to="/onboarding">View Onboarding →</Link></section>
        <div className="role-panel-grid role-dashboard-grid">{sections.filter(([key]) => !featured.includes(key)).map(([key]) => dashboardCard(key))}</div>
      </>}
    </div>;
  }
  return <div className={`role-dashboard role-dashboard-${role.toLowerCase().replace(' ', '-')}`}>
    <div className={`hero ${role === 'Admin' ? 'admin-hero' : role === 'Manager' ? 'manager-hero' : 'leader-hero'}`}>
      <div><div className="hero-kicker">{role} workspace</div><h1>Welcome, <span>{name}</span></h1><p>Metrics and records are returned by your active workspace scope.</p></div>
      {unread !== undefined && <div className="hero-date">{unread} unread notifications</div>}
    </div>
    {query.isPending && <p role="status">Loading workspace dashboard…</p>}
    {query.isError && <div role="alert" className="glass-card status error">Dashboard data is unavailable. No metrics were inferred.</div>}
    {query.isError && <button className="secondary-button" onClick={() => void query.refetch()}>Retry</button>}
    {query.data && <>
      <div className="role-panel-grid role-dashboard-grid">{sections.map(([key, value]) => {
        const section = value && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : { status: 'ready', data: value };
        return <DashboardSectionCard key={key} sectionKey={key} section={section} />;
      })}</div>
      {sections.length === 0 && <section className="glass-card"><p className="status">The server returned no dashboard sections for this account.</p></section>}
    </>}
  </div>;
}

function OrganizationStaffCatalog({ preferredDepartmentId = '', onDepartmentCreated, onDesignationCreated }: {
  preferredDepartmentId?: string; onDepartmentCreated?: (id: string) => void; onDesignationCreated?: (id: string) => void;
} = {}) {
  const client = useQueryClient();
  const departments = useQuery({ queryKey: ['organization-staff-catalog', 'departments'], queryFn: () => api<PagePayload>('/api/v1/organization/departments?per_page=100') });
  const designations = useQuery({ queryKey: ['organization-staff-catalog', 'designations'], queryFn: () => api<PagePayload>('/api/v1/organization/designations?per_page=100') });
  const [department, setDepartment] = useState({ code: '', name: '' });
  const [designation, setDesignation] = useState({ department_id: preferredDepartmentId, code: '', name: '' });
  const refresh = () => { void client.invalidateQueries({ queryKey: ['organization-staff-catalog'] }); void client.invalidateQueries({ queryKey: ['provision-catalog'] }); void client.invalidateQueries({ queryKey: ['role-panels'] }); };
  const createDepartment = useMutation({ mutationFn: () => api<PagePayload>('/api/v1/organization/departments', { method: 'POST', body: JSON.stringify({ ...department, status: 'active' }) }), onSuccess: (response) => {
    const created = response.data as Row | undefined;
    setDepartment({ code: '', name: '' });
    if (created?.id) { setDesignation((current) => ({ ...current, department_id: String(created.id) })); onDepartmentCreated?.(String(created.id)); }
    refresh();
  } });
  const createDesignation = useMutation({ mutationFn: () => api<PagePayload>('/api/v1/organization/designations', { method: 'POST', body: JSON.stringify({ ...designation, department_id: Number(designation.department_id), status: 'active' }) }), onSuccess: (response) => {
    const created = response.data as Row | undefined;
    if (created?.id) onDesignationCreated?.(String(created.id));
    setDesignation((current) => ({ ...current, code: '', name: '' })); refresh();
  } });
  return <section className="glass-card employee-data-card"><h2>Departments and staff designations</h2><p>Create the correct department and job title before inviting HR or other employees. Account role and designation remain separate.</p>
    <div className="organization-staff-forms"><form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); createDepartment.mutate(); }}><h3>Add department</h3>
      <label>Code<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value={department.code} onChange={(event) => setDepartment({ ...department, code: event.target.value.toUpperCase() })} /></label>
      <label>Name<input required maxLength={120} value={department.name} onChange={(event) => setDepartment({ ...department, name: event.target.value })} /></label>
      <button disabled={createDepartment.isPending}>{createDepartment.isPending ? 'Saving…' : 'Create department'}</button>
      {createDepartment.isError && <p role="alert" className="status error">{createDepartment.error instanceof ApiError ? createDepartment.error.message : 'Department was not created.'}</p>}</form>
      <form className="employee-action-form" onSubmit={(event) => { event.preventDefault(); createDesignation.mutate(); }}><h3>Add designation</h3>
        <label>Department<select required value={designation.department_id} onChange={(event) => setDesignation({ ...designation, department_id: event.target.value })}><option value="">Select department</option>{rows(departments.data?.data).filter((row) => row.status === 'active').map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name)}</option>)}</select></label>
        <label>Code<input required maxLength={32} pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value={designation.code} onChange={(event) => setDesignation({ ...designation, code: event.target.value.toUpperCase() })} /></label>
        <label>Job title<input required maxLength={120} value={designation.name} onChange={(event) => setDesignation({ ...designation, name: event.target.value })} /></label>
        <button disabled={createDesignation.isPending || departments.isPending || departments.isError}>{createDesignation.isPending ? 'Saving…' : 'Create designation'}</button>
        {createDesignation.isError && <p role="alert" className="status error">{createDesignation.error instanceof ApiError ? createDesignation.error.message : 'Designation was not created.'}</p>}</form></div>
    {(departments.isError || designations.isError) && <p role="alert" className="status error">The organization catalog could not be loaded.</p>}
    {!designations.isPending && !designations.isError && <p className="status">{rows(designations.data?.data).filter((row) => row.status === 'active' && String(row.code) !== 'REVIEW-SYSADMIN').length} active staff designations available for employee invitations.</p>}
  </section>;
}

export function EmployeeProvisioning({ workspace = 'HR' }: { workspace?: 'HR' | 'Admin' }) {
  const client = useQueryClient();
  const sources = useQueries({ queries: [
    { queryKey: ['provision-catalog', 'departments'], queryFn: () => api<PagePayload>('/api/v1/organization/departments?per_page=100') },
    { queryKey: ['provision-catalog', 'designations'], queryFn: () => api<PagePayload>('/api/v1/organization/designations?per_page=100') },
    { queryKey: ['provision-catalog', 'offices'], queryFn: () => api<PagePayload>('/api/v1/organization/offices?per_page=100') },
    { queryKey: ['provision-catalog', 'teams'], queryFn: () => api<PagePayload>('/api/v1/organization/teams?per_page=100') },
    { queryKey: ['provision-catalog', 'employees'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?reporting_manager_eligible=1&per_page=100') },
  ] });
  const emptyForm = { full_name: '', official_email: '', mobile_number: '', department_id: '', designation_id: '', office_id: '', reporting_manager_employee_id: '', team_id: '', joining_date: '', pre_onboarding_date: '', employment_type: '', role: 'Employee' };
  const [form, setForm] = useState(emptyForm);
  const submissionLock = useRef(false);
  const save = useMutation({
    mutationFn: () => api<PagePayload>('/api/v1/employees', { method: 'POST', body: JSON.stringify(buildEmployeeProvisioningPayload(form, workspace === 'Admin' ? form.role as 'Employee' | 'HR' : 'Employee')) }),
    onSuccess: () => {
      setForm(emptyForm);
      void Promise.all([
        client.invalidateQueries({ queryKey: ['role-panels'] }),
        client.invalidateQueries({ queryKey: ['role-dashboard'] }),
        client.invalidateQueries({ queryKey: ['provision-catalog'] }),
        client.invalidateQueries({ queryKey: ['onboarding-provisioning-catalogs'] }),
      ]);
    },
  });
  const lists = sources.map((query) => rows(query.data?.data));
  const departmentId = form.department_id;
  const matchingDesignations = provisioningDesignations(lists[1], departmentId);
  const matchingTeams = provisioningTeams(lists[3], departmentId, form.office_id);
  const fieldError = (field: string) => save.error instanceof ApiError ? save.error.errors?.[field]?.[0] : undefined;
  const select = (label: string, value: string, key: keyof typeof form, choices: Row[], filter?: (row: Row) => boolean, allowNull = false, onChange?: (value: string) => void) => <label>{label}<select required={!allowNull} value={value} onChange={(event) => { if (onChange) onChange(event.target.value); else setForm((current) => ({ ...current, [key]: event.target.value })); }}><option value="">{allowNull ? 'None' : 'Select'}</option>{choices.filter((row) => !filter || filter(row)).map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name ?? row.title ?? row.employee_number ?? row.id)}</option>)}</select>{fieldError(key) && <span role="alert" className="field-error">{fieldError(key)}</span>}</label>;
  return <section className="glass-card"><h2>Create employee and issue invitation</h2><p>Choose Employee for a regular employee or HR for HR staff. The invitation and onboarding approval control when the account can sign in.</p>
    {sources.some((query) => query.isError) && <p role="alert" className="status error">Required organization or reporting data could not be loaded; employee creation is unavailable.</p>}
    {workspace === 'Admin' && form.department_id && matchingDesignations.length === 0 && <details className="provision-catalog-help" open><summary>Add the missing staff designation here</summary><p>The review database contains only the bootstrap administrator title in this department. Create the correct department and job title below; your employee form stays filled.</p>
      <OrganizationStaffCatalog preferredDepartmentId={form.department_id} onDepartmentCreated={(id) => setForm((current) => ({ ...current, department_id: id, designation_id: '' }))} onDesignationCreated={(id) => setForm((current) => ({ ...current, designation_id: id }))} /></details>}
    <form className="role-form role-provision-form" onSubmit={(event) => { event.preventDefault(); if (submissionLock.current || save.isPending) return; submissionLock.current = true; save.mutate(undefined, { onSettled: () => { submissionLock.current = false; } }); }}>
      {workspace === 'Admin' && <label>Account workspace<select value={form.role} onChange={(event) => setForm((current) => ({ ...current, role: event.target.value, department_id: '', designation_id: '', team_id: '' }))}><option value="Employee">Employee</option><option value="HR">HR</option></select>{fieldError('role') && <span role="alert" className="field-error">{fieldError('role')}</span>}</label>}
      <label>Full name<input required maxLength={255} value={form.full_name} onChange={(e) => setForm((s) => ({ ...s, full_name: e.target.value }))} />{fieldError('full_name') && <span role="alert" className="field-error">{fieldError('full_name')}</span>}</label>
      <label>Official email<input required type="email" maxLength={254} value={form.official_email} onChange={(e) => setForm((s) => ({ ...s, official_email: e.target.value }))} />{fieldError('official_email') && <span role="alert" className="field-error">{fieldError('official_email')}</span>}</label>
      <label>Mobile number<input required maxLength={32} value={form.mobile_number} onChange={(e) => setForm((s) => ({ ...s, mobile_number: e.target.value }))} />{fieldError('mobile_number') && <span role="alert" className="field-error">{fieldError('mobile_number')}</span>}</label>
      <label>Department<select required value={form.department_id} onChange={(event) => setForm((current) => changeProvisioningDepartment(current, event.target.value))}><option value="">Select department</option>{activeProvisioningRows(lists[0]).map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name)}</option>)}</select>{fieldError('department_id') && <span role="alert" className="field-error">{fieldError('department_id')}</span>}</label>
      <label>Designation<select required value={form.designation_id} onChange={(event) => setForm((current) => ({ ...current, designation_id: event.target.value }))}><option value="">Select designation</option>{matchingDesignations.map((row) => <option key={String(row.id)} value={String(row.id)}>{String(row.name)}</option>)}</select>{fieldError('designation_id') && <span role="alert" className="field-error">{fieldError('designation_id')}</span>}</label>
      {workspace !== 'Admin' && form.department_id && matchingDesignations.length === 0 && <p className="provision-field-note">No staff designation exists in this department. Ask Admin to add the appropriate title under Organization.</p>}
      {select('Office', form.office_id, 'office_id', lists[2], (row) => row.status === 'active', false, (officeId) => setForm((current) => changeProvisioningOffice(current, officeId, lists[3])))}
      {select('Reporting manager', form.reporting_manager_employee_id, 'reporting_manager_employee_id', lists[4], (row) => row.status === 'active')}
      {select('Team', form.team_id, 'team_id', matchingTeams, undefined, true)}
      <label>Joining date<input type="date" required value={form.joining_date} onChange={(e) => setForm((s) => ({ ...s, joining_date: e.target.value }))} />{fieldError('joining_date') && <span role="alert" className="field-error">{fieldError('joining_date')}</span>}</label>
      <label>Pre-onboarding date<input type="date" required max={form.joining_date || undefined} value={form.pre_onboarding_date} onChange={(e) => setForm((s) => ({ ...s, pre_onboarding_date: e.target.value }))} />{fieldError('pre_onboarding_date') && <span role="alert" className="field-error">{fieldError('pre_onboarding_date')}</span>}</label>
      <label>Employment type<select required value={form.employment_type} onChange={(e) => setForm((s) => ({ ...s, employment_type: e.target.value }))}><option value="">Select employment type</option>{employeeEmploymentTypeOptions.map((employmentType) => <option key={employmentType} value={employmentType}>{employmentType}</option>)}</select>{fieldError('employment_type') && <span role="alert" className="field-error">{fieldError('employment_type')}</span>}</label>
      <button className="primary-button" disabled={sources.some((query) => query.isPending || query.isError) || save.isPending}>Create and send invitation</button>
    </form>
    {save.isError && <p role="alert" className="status error">{save.error instanceof ApiError ? save.error.message : 'Employee could not be provisioned.'}</p>}
    {save.data && <p role="status">Employee provisioned. {((save.data.data as Row | undefined)?.invitation_delivery_status === 'sent') ? 'Invitation email delivery succeeded.' : 'The server did not confirm invitation delivery.'}</p>}
  </section>;
}

export function OnboardingReviewQueue() {
  const client = useQueryClient(); const query = useQuery({ queryKey: ['hr-onboarding-review'], queryFn: () => api<PagePayload>('/api/v1/onboarding/review-queue?per_page=50') });
  const [decision, setDecision] = useState<Record<string, string>>({}); const [notes, setNotes] = useState<Record<string, string>>({});
  const review = useMutation({ mutationFn: ({ id, value }: { id: string; value: string }) => api(`/api/v1/employees/${encodeURIComponent(id)}/onboarding/review`, { method: 'POST', body: JSON.stringify({ decision: value, notes: notes[id]?.trim() || undefined }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['hr-onboarding-review'] }); } });
  return <section className="glass-card employee-data-card"><h2>Candidate onboarding reviews</h2>{query.isPending && <p role="status">Loading review queue…</p>}{query.isError && <p role="alert" className="status error">Onboarding queue is unavailable for this workspace.</p>}
    {rows(query.data?.data).map((row, index) => { const id = String(row.employee_id ?? row.id ?? ''); if (!id) return null; const selected = decision[id] ?? 'approved'; return <form key={id || index} className="role-approval-row" onSubmit={(event) => { event.preventDefault(); review.mutate({ id, value: selected }); }}><p>{safeFields(row).map(([k,v]) => `${k}: ${v}`).join(' · ')}</p><label>Review decision<select value={selected} onChange={(e) => setDecision((s) => ({ ...s, [id]: e.target.value }))}><option value="approved">Approve</option><option value="correction_required">Request corrections</option><option value="rejected">Reject</option></select></label>{selected !== 'approved' && <label>Required review notes<textarea required minLength={1} maxLength={2000} value={notes[id] ?? ''} onChange={(e) => setNotes((s) => ({ ...s, [id]: e.target.value }))} /></label>}<button className="primary-button" disabled={review.isPending || (selected !== 'approved' && !notes[id]?.trim())}>Save review</button></form>; })}
    {review.isError && <p role="alert" className="status error">{review.error instanceof ApiError ? review.error.message : 'Review was not saved.'}</p>}{review.isSuccess && <p role="status">Review saved through the onboarding API.</p>}</section>;
}

export function OnboardingDocumentReviewQueue() {
  const client = useQueryClient(); const query = useQuery({ queryKey: ['hr-document-review'], queryFn: () => api<PagePayload>('/api/v1/onboarding/document-review-queue?per_page=50') });
  const [choices, setChoices] = useState<Record<string, { status: string; reason: string }>>({});
  const review = useMutation({ mutationFn: ({ employeeId, documentId, choice }: { employeeId: string; documentId: string; choice: { status: string; reason: string } }) => api(`/api/v1/employees/${encodeURIComponent(employeeId)}/documents/${encodeURIComponent(documentId)}/review`, { method: 'PUT', body: JSON.stringify({ verification_status: choice.status, decision_reason_code: choice.reason }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['hr-document-review'] }); } });
  return <section className="glass-card employee-data-card"><h2>Candidate document review</h2>{query.isPending && <p role="status">Loading document review queue…</p>}{query.isError && <p role="alert" className="status error">Private document review queue is unavailable.</p>}
    {rows(query.data?.data).map((row, index) => { const employeeId = String(row.employee_id ?? ''); const documentId = String(row.id ?? row.document_id ?? ''); if (!employeeId || !documentId) return null; const key = `${employeeId}:${documentId}`; const choice = choices[key] ?? { status: 'verified', reason: 'hr_approved' }; return <form className="role-approval-row" key={key || index} onSubmit={(event) => { event.preventDefault(); review.mutate({ employeeId, documentId, choice }); }}><p>{safeFields(row).map(([k,v]) => `${k}: ${v}`).join(' · ')}</p><label>Verification<select value={choice.status} onChange={(event) => setChoices((old) => ({ ...old, [key]: { ...choice, status: event.target.value, reason: event.target.value === 'verified' ? 'hr_approved' : 'illegible' } }))}><option value="verified">Verified</option><option value="rejected">Rejected</option></select></label>{choice.status === 'rejected' && <label>Rejection reason<select value={choice.reason} onChange={(event) => setChoices((old) => ({ ...old, [key]: { ...choice, reason: event.target.value } }))}><option value="incorrect_employer">Incorrect employer</option><option value="missing_pages">Missing pages</option><option value="illegible">Illegible</option><option value="document_unavailable">Document unavailable</option></select></label>}<button className="primary-button" disabled={review.isPending}>Save document review</button></form>; })}
    {review.isError && <p role="alert" className="status error">{review.error instanceof ApiError ? review.error.message : 'Document review was not saved.'}</p>}{review.isSuccess && <p role="status">Document review saved.</p>}</section>;
}

export function ManagerProjectFinance() {
  const projects = useQuery({ queryKey: ['manager-finance-projects'], queryFn: () => api<PagePayload>('/api/v1/projects?per_page=100') });
  const available = rows(projects.data?.data); const [projectId, setProjectId] = useState('');
  const report = useQuery({ queryKey: ['manager-project-finance', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/finance`) });
  return <section className="glass-card"><h2>Authorized project finance</h2><p>Financial details load only after selecting a project and remain subject to server-side finance permissions.</p>
    {projects.isError && <p role="alert" className="status error">Project list is unavailable.</p>}
    <label className="role-form">Project<select value={projectId} onChange={(event) => setProjectId(event.target.value)}><option value="">Select a project</option>{available.map((project) => <option key={String(project.id)} value={String(project.id)}>{String(project.name ?? project.code ?? project.id)}</option>)}</select></label>
    {report.isPending && projectId && <p role="status">Loading authorized project financial report…</p>}
    {report.isError && <p role="alert" className="status error">Financial report could not be loaded for this project or workspace.</p>}
    {report.data && <pre className="role-dashboard-data">{JSON.stringify(sanitize(report.data.data), null, 2)}</pre>}
  </section>;
}

export function TaskManagement() {
  const client = useQueryClient();
  const projects = useQuery({ queryKey: ['workspace-task-projects'], queryFn: () => api<PagePayload>('/api/v1/projects?per_page=100') });
  const [projectId, setProjectId] = useState(''); const [form, setForm] = useState({ title: '', description: '', priority: 'normal', starts_on: '', due_on: '', assigned_employee_id: '', assigned_team_id: '' });
  const taskQuery = useQuery({ queryKey: ['workspace-project-tasks', projectId], enabled: Boolean(projectId), queryFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks?per_page=50`) });
  const add = useMutation({ mutationFn: () => api<PagePayload>(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks`, { method: 'POST', body: JSON.stringify({ title: form.title.trim(), description: form.description.trim() || null, priority: form.priority, starts_on: form.starts_on || null, due_on: form.due_on || null, assigned_employee_id: form.assigned_employee_id ? Number(form.assigned_employee_id) : null, assigned_team_id: form.assigned_team_id ? Number(form.assigned_team_id) : null }) }), onSuccess: () => { setForm({ title: '', description: '', priority: 'normal', starts_on: '', due_on: '', assigned_employee_id: '', assigned_team_id: '' }); void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const taskState = useMutation({ mutationFn: ({ id, status }: { id: string; status: string }) => api(`/api/v1/projects/${encodeURIComponent(projectId)}/tasks/${encodeURIComponent(id)}/status`, { method: 'POST', body: JSON.stringify({ status }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['workspace-project-tasks', projectId] }); } });
  const tasks = rows(taskQuery.data?.data);
  return <div className="role-task-workspace"><section className="glass-card"><h2>Project task management</h2><label className="role-form">Project<select value={projectId} onChange={(event) => setProjectId(event.target.value)}><option value="">Select an authorized project</option>{rows(projects.data?.data).map((project) => <option key={String(project.id)} value={String(project.id)}>{String(project.name ?? project.project_code ?? project.id)}</option>)}</select></label>
      {projects.isError && <p role="alert" className="status error">Project scope could not be loaded.</p>}
      {projectId && <form className="role-form role-task-form" onSubmit={(event) => { event.preventDefault(); add.mutate(); }}><h3>Create and assign task</h3><label>Title<input required maxLength={190} value={form.title} onChange={(e) => setForm((s) => ({ ...s, title: e.target.value }))} /></label><label>Description<textarea maxLength={10000} value={form.description} onChange={(e) => setForm((s) => ({ ...s, description: e.target.value }))} /></label><label>Priority<select value={form.priority} onChange={(e) => setForm((s) => ({ ...s, priority: e.target.value }))}><option>low</option><option>normal</option><option>high</option><option>urgent</option></select></label><label>Employee assignee ID (optional)<input type="number" min="1" value={form.assigned_employee_id} onChange={(e) => setForm((s) => ({ ...s, assigned_employee_id: e.target.value }))} /></label><label>Team assignee ID (optional)<input type="number" min="1" value={form.assigned_team_id} onChange={(e) => setForm((s) => ({ ...s, assigned_team_id: e.target.value }))} /></label><label>Start date<input type="date" value={form.starts_on} onChange={(e) => setForm((s) => ({ ...s, starts_on: e.target.value }))} /></label><label>Due date<input type="date" min={form.starts_on || undefined} value={form.due_on} onChange={(e) => setForm((s) => ({ ...s, due_on: e.target.value }))} /></label><button className="primary-button" disabled={add.isPending}>Create task</button></form>}
      {add.isError && <p role="alert" className="status error">{add.error instanceof ApiError ? add.error.message : 'Task was not created.'}</p>}{add.isSuccess && <p role="status">Task created by the authorized project API.</p>}
    </section>
    <section className="glass-card employee-data-card"><h2>Task progress</h2>{!projectId ? <p className="status">Select a project to load its authorized tasks.</p> : taskQuery.isPending ? <p role="status">Loading project tasks…</p> : taskQuery.isError ? <p role="alert" className="status error">Task list is unavailable for this project or workspace.</p> : tasks.length === 0 ? <p className="status">No tasks returned.</p> : <div className="employee-table-wrap"><table><thead><tr><th>Task</th><th>Assignment and dates</th><th>Status</th></tr></thead><tbody>{tasks.map((task, index) => { const id = String(task.id ?? index); return <tr key={id}><td><strong>{String(task.title ?? 'Task')}</strong><br />{String(task.description ?? '')}</td><td>{safeFields(task).filter(([key]) => /assigned|due|start|priority|completion|project/.test(key)).map(([key,value]) => `${key}: ${value}`).join(' · ')}</td><td><select aria-label={`Change status for ${String(task.title ?? id)}`} value={String(task.status ?? 'not_started')} onChange={(event) => taskState.mutate({ id, status: event.target.value })}>{['not_started','in_progress','pending_review','completed','on_hold'].map((status) => <option key={status} value={status}>{status.replaceAll('_',' ')}</option>)}</select></td></tr>; })}</tbody></table></div>}{taskState.isError && <p role="alert" className="status error">Task status was not changed.</p>}</section>
  </div>;
}

export function ProjectManagement() {
  const client = useQueryClient(); const projects = useQuery({ queryKey: ['workspace-project-list'], queryFn: () => api<PagePayload>('/api/v1/projects?per_page=50') });
  const employees = useQuery({ queryKey: ['workspace-project-managers'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?status=active&per_page=100') });
  const [form, setForm] = useState({ project_code: '', name: '', client_or_partner: '', description: '', project_manager_employee_id: '', starts_on: '', ends_on: '' });
  const create = useMutation({ mutationFn: () => api<PagePayload>('/api/v1/projects', { method: 'POST', body: JSON.stringify({ ...form, project_manager_employee_id: Number(form.project_manager_employee_id) }) }), onSuccess: () => { setForm({ project_code: '', name: '', client_or_partner: '', description: '', project_manager_employee_id: '', starts_on: '', ends_on: '' }); void client.invalidateQueries({ queryKey: ['workspace-project-list'] }); } });
  return <div className="role-task-workspace"><section className="glass-card"><h2>Create project</h2><p>Budget, revenue and project status are controlled by separate authorized finance workflows.</p><form className="role-form" onSubmit={(event) => { event.preventDefault(); create.mutate(); }}><label>Project code<input required maxLength={48} pattern="[A-Za-z0-9_-]+" value={form.project_code} onChange={(e) => setForm((s) => ({ ...s, project_code: e.target.value }))} /></label><label>Name<input required maxLength={190} value={form.name} onChange={(e) => setForm((s) => ({ ...s, name: e.target.value }))} /></label><label>Client or partner<input required maxLength={190} value={form.client_or_partner} onChange={(e) => setForm((s) => ({ ...s, client_or_partner: e.target.value }))} /></label><label>Description<textarea required maxLength={10000} value={form.description} onChange={(e) => setForm((s) => ({ ...s, description: e.target.value }))} /></label><label>Project manager<select required value={form.project_manager_employee_id} onChange={(e) => setForm((s) => ({ ...s, project_manager_employee_id: e.target.value }))}><option value="">Select an employee</option>{rows(employees.data?.data).map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>)}</select></label><label>Start date<input type="date" required value={form.starts_on} onChange={(e) => setForm((s) => ({ ...s, starts_on: e.target.value }))} /></label><label>End date<input type="date" required min={form.starts_on || undefined} value={form.ends_on} onChange={(e) => setForm((s) => ({ ...s, ends_on: e.target.value }))} /></label><button className="primary-button" disabled={create.isPending || employees.isError || employees.isPending}>Create project</button></form>{create.isError && <p role="alert" className="status error">{create.error instanceof ApiError ? create.error.message : 'Project was not created.'}</p>}{create.isSuccess && <p role="status">Project created by the server.</p>}</section>
    <DataPanel panel={{ title: 'Authorized projects', endpoint: '/api/v1/projects?per_page=50' }} data={projects.data} pending={projects.isPending} error={projects.isError} retry={() => void projects.refetch()} /></div>;
}

export function AssetAssignments() {
  const client = useQueryClient(); const employees = useQuery({ queryKey: ['asset-employee-list'], queryFn: () => api<PagePayload>('/api/v1/employee-directory?per_page=100') });
  const [employeeId, setEmployeeId] = useState(''); const [returned, setReturned] = useState<Record<string, string>>({});
  const assignments = useQuery({ queryKey: ['asset-assignments', employeeId], enabled: Boolean(employeeId), queryFn: () => api<PagePayload>(`/api/v1/assets?employee_id=${encodeURIComponent(employeeId)}&per_page=50`) });
  const markReturned = useMutation({ mutationFn: ({ assignmentId, status }: { assignmentId: string; status: string }) => api(`/api/v1/asset-assignments/${encodeURIComponent(assignmentId)}/return`, { method: 'POST', body: JSON.stringify({ returned_on: returned[assignmentId], status }) }), onSuccess: () => { void client.invalidateQueries({ queryKey: ['asset-assignments', employeeId] }); } });
  return <section className="glass-card employee-data-card"><h2>Employee asset assignments</h2><label className="role-form">Employee<select value={employeeId} onChange={(event) => setEmployeeId(event.target.value)}><option value="">Select an employee</option>{rows(employees.data?.data).map((employee) => <option key={String(employee.id)} value={String(employee.id)}>{String(employee.name ?? employee.employee_number ?? employee.id)}</option>)}</select></label>
    {employees.isError && <p role="alert" className="status error">Employee directory is unavailable.</p>}{assignments.isPending && employeeId && <p role="status">Loading employee assignments…</p>}{assignments.isError && <p role="alert" className="status error">Assignment history is unavailable for this employee or workspace.</p>}
    {rows(assignments.data?.data).map((row, index) => { const id = String(row.id ?? ''); return <div className="role-lifecycle-row" key={id || index}><p>{safeFields(row).map(([k,v]) => `${k}: ${v}`).join(' · ')}</p>{row.status === 'issued' && id && <><label>Return date<input type="date" value={returned[id] ?? today()} onChange={(event) => setReturned((current) => ({ ...current, [id]: event.target.value }))} /></label><div className="role-action-row">{['returned','lost','cleared'].map((status) => <button key={status} className="secondary-button" disabled={!returned[id] || markReturned.isPending} onClick={() => markReturned.mutate({ assignmentId: id, status })}>{status.replaceAll('_',' ')}</button>)}</div></>}</div>; })}
    {markReturned.isError && <p role="alert" className="status error">{markReturned.error instanceof ApiError ? markReturned.error.message : 'Asset return was not saved.'}</p>}{markReturned.isSuccess && <p role="status">Asset assignment updated.</p>}
  </section>;
}

export function BiometricSyncPanel({ compact = false }: { compact?: boolean }) {
  const client = useQueryClient(); const devices = useQuery({ queryKey: ['biometric-device-status'], queryFn: () => api<PagePayload>('/api/v1/biometric/devices?per_page=100') });
  const [deviceId, setDeviceId] = useState(''); const [file, setFile] = useState<File | null>(null);
  const batches = useQuery({ queryKey: ['biometric-ingestion-batches', deviceId], enabled: Boolean(deviceId), queryFn: () => api<PagePayload>(`/api/v1/biometric/devices/${encodeURIComponent(deviceId)}/ingestion-batches?per_page=30`) });
  const preview = useMutation({ mutationFn: (upload: File) => { const body = new FormData(); body.set('file', upload); return api<PagePayload>(`/api/v1/biometric/devices/${encodeURIComponent(deviceId)}/attendance-imports/preview`, { method: 'POST', body }); } });
  const confirm = useMutation({ mutationFn: () => { const data = preview.data?.data as Row | undefined; if (!file || typeof data?.preview_key !== 'string') throw new Error('Create a valid preview before confirming.'); const body = new FormData(); body.set('file', file); body.set('preview_key', data.preview_key); return api<PagePayload>(`/api/v1/biometric/devices/${encodeURIComponent(deviceId)}/attendance-imports/confirm`, { method: 'POST', body }); }, onSuccess: () => { void client.invalidateQueries({ queryKey: ['biometric-ingestion-batches', deviceId] }); } });
  const deviceRows = rows(devices.data?.data); const batchRows = rows(batches.data?.data); const selectedDevice = deviceRows.find((row) => String(row.id) === deviceId);
  return <section className={`glass-card employee-data-card ${compact ? 'biometric-compact' : ''}`}><h2>Biometric synchronization status</h2>
    <p className="status">Shows server-received ingestion status. It does not confirm a direct live connection to the terminal or its ADMS service.</p>
    {devices.isPending && <p role="status">Loading authorized biometric devices…</p>}{devices.isError && <p role="alert" className="status error">Biometric device status is unavailable for this workspace.</p>}
    {deviceRows.length > 0 && <label className="role-form">Device<select value={deviceId} onChange={(event) => { setDeviceId(event.target.value); preview.reset(); confirm.reset(); }}><option value="">Select a registered device</option>{deviceRows.map((device) => <option key={String(device.id)} value={String(device.id)}>{String(device.name ?? device.code ?? device.id)} · {String(device.serial_number ?? 'serial unavailable')}</option>)}</select></label>}
    {selectedDevice && <p className="biometric-state">{safeFields(selectedDevice).filter(([key]) => /status|serial|last seen|last synced|timezone|office|manufacturer|model/.test(key)).map(([key,value]) => `${key}: ${value}`).join(' · ') || 'Device registered; no synchronization metadata returned.'}</p>}
    {deviceId && <>
      <div className="biometric-import"><h3>Authorized manual attendance import</h3><p>CSV/XLSX preview is validated by the server; only a reviewed preview can be confirmed.</p><form className="role-form" onSubmit={(event) => { event.preventDefault(); if (file) preview.mutate(file); }}><label>Attendance file<input type="file" accept=".csv,.xlsx,.xls" required onChange={(event) => { setFile(event.target.files?.[0] ?? null); preview.reset(); confirm.reset(); }} /></label><button className="secondary-button" disabled={!file || preview.isPending}>Preview import</button></form>
        {preview.isError && <p role="alert" className="status error">{preview.error instanceof ApiError ? preview.error.message : 'The file preview failed.'}</p>}
        {preview.data && <div><p role="status">Review the server’s validation summary before confirming.</p><pre className="role-dashboard-data">{JSON.stringify(sanitize(preview.data.data), null, 2)}</pre><button className="primary-button" disabled={confirm.isPending} onClick={() => confirm.mutate()}>Confirm this preview</button></div>}
        {confirm.isError && <p role="alert" className="status error">{confirm.error instanceof ApiError ? confirm.error.message : 'The import was not confirmed.'}</p>}{confirm.data && <p role="status">Import result returned by the server. Refreshing synchronization history…</p>}
      </div>
      <div className="biometric-batches"><h3>Recent ingestion batches</h3>{batches.isPending && <p role="status">Loading ingestion history…</p>}{batches.isError && <p role="alert" className="status error">Ingestion history is unavailable.</p>}{batchRows.length === 0 && !batches.isPending && !batches.isError && <p className="status">No ingestion batches are recorded for this device.</p>}{batchRows.map((batch, index) => <div className="role-lifecycle-row" key={String(batch.id ?? index)}><strong>Batch {String(batch.id ?? index + 1)} · {String(batch.status ?? 'unknown')}</strong><p>{safeFields(batch).filter(([key]) => /source|records|retry|error|started|completed|created/.test(key)).map(([key,value]) => `${key}: ${value}`).join(' · ')}</p></div>)}</div>
    </>}
  </section>;
}
