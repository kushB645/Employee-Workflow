import { useEffect, useMemo, useState, type CSSProperties, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { NavLink, Route, Routes, useNavigate } from 'react-router-dom';
import { ApiError, api, currentUser, logout, switchWorkspace, type CurrentUser } from './api';
import { backgrounds, defaultTheme, glass, loadTheme, saveTheme, type ThemeChoice } from './theme';
import { roleFromWorkspace, type Role } from './workspace';

type NavItem = { label: string; path: string; icon: string; endpoint?: string };

const navigation: Record<Role, NavItem[]> = {
  Employee: [
    { label: 'Dashboard', path: '/', icon: '⌂' }, { label: 'Attendance', path: '/attendance', icon: '▦' },
    { label: 'Tasks', path: '/tasks', icon: '◇' }, { label: 'Meetings', path: '/meetings', icon: '♧' },
    { label: 'Leave', path: '/leave', icon: '◒' }, { label: 'Overtime', path: '/overtime', icon: '◷' },
    { label: 'On Duty', path: '/on-duty', icon: '▣' }, { label: 'Work Summary', path: '/work-summary', icon: '▥' },
    { label: 'TCR', path: '/tcr', icon: '▤' }, { label: 'Notifications', path: '/notifications', icon: '♢', endpoint: '/api/v1/notifications' },
    { label: 'Policies', path: '/policies', icon: '▧' },
  ],
  'Team Leader': [
    { label: 'Dashboard', path: '/', icon: '⌂' }, { label: 'My Team', path: '/team', icon: '♧' },
    { label: 'Assignments', path: '/assignments', icon: '▣' }, { label: 'Attendance', path: '/attendance', icon: '▦' },
    { label: 'Tasks', path: '/tasks', icon: '◇' }, { label: 'Work Summaries', path: '/work-summary', icon: '▥' },
    { label: 'TCR Review', path: '/tcr', icon: '▤' }, { label: 'Approvals', path: '/approvals', icon: '✓', endpoint: '/api/v1/approvals' },
    { label: 'Meetings', path: '/meetings', icon: '♧' }, { label: 'Performance', path: '/performance', icon: '◈' },
  ],
  Manager: [
    { label: 'Dashboard', path: '/', icon: '⌂' }, { label: 'My Team', path: '/team', icon: '♧' },
    { label: 'Projects', path: '/projects', icon: '▣' }, { label: 'Tasks', path: '/tasks', icon: '◇' },
    { label: 'Attendance', path: '/attendance', icon: '▦' }, { label: 'Work Summaries', path: '/work-summary', icon: '▥' },
    { label: 'Finance', path: '/finance', icon: '◉' }, { label: 'Approvals', path: '/approvals', icon: '✓', endpoint: '/api/v1/approvals' },
    { label: 'Leave', path: '/leave', icon: '◒' }, { label: 'Meetings', path: '/meetings', icon: '♧' },
    { label: 'Performance', path: '/performance', icon: '◈' },
  ],
  HR: [
    { label: 'Dashboard', path: '/', icon: '⌂' }, { label: 'Employees', path: '/employees', icon: '♧' },
    { label: 'Onboarding', path: '/onboarding', icon: '⊕' }, { label: 'Attendance & TCR', path: '/attendance', icon: '▦' },
    { label: 'Leave Management', path: '/leave', icon: '◒' }, { label: 'Performance', path: '/performance', icon: '◈' },
    { label: 'Salary & Incentives', path: '/salary', icon: '◉' }, { label: 'Assets', path: '/assets', icon: '▣' },
    { label: 'Employee Exit', path: '/exit', icon: '↗' }, { label: 'Bulk Import', path: '/import', icon: '⇧' },
    { label: 'Directory', path: '/directory', icon: '▧' }, { label: 'Policies', path: '/policies', icon: '▥' },
    { label: 'Reports', path: '/reports', icon: '▤' },
  ],
  Admin: [
    { label: 'Dashboard', path: '/', icon: '⌂' }, { label: 'Employees', path: '/employees', icon: '♧' },
    { label: 'Organization', path: '/organization', icon: '▣' }, { label: 'Offices', path: '/offices', icon: '▥' },
    { label: 'Devices', path: '/devices', icon: '▤' }, { label: 'Permissions', path: '/permissions', icon: '◇' },
    { label: 'Reports', path: '/reports', icon: '◈' }, { label: 'Settings', path: '/settings', icon: '⚙' },
  ],
};

function themeStyles(theme: ThemeChoice): CSSProperties {
  const b = backgrounds[theme.background] ?? backgrounds[defaultTheme.background];
  const g = glass[theme.glass] ?? glass[defaultTheme.glass];
  return {
    '--b1': b.base, '--b2': b.wash, '--gl': b.glow, '--a': b.accent, '--sb': b.sidebar,
    '--cd': g.card, '--pn': g.panel, '--ink': g.ink, '--mu': g.muted, '--ln': g.line,
  } as CSSProperties;
}

function Card({ title, children, className = '' }: { title: string; children: ReactNode; className?: string }) {
  return <section className={`glass-card ${className}`}><h2>{title}</h2>{children}</section>;
}

function Empty({ label }: { label: string }) {
  return <div className="empty-state"><span aria-hidden="true">◌</span><p>{label}</p></div>;
}

function Metric({ title, value, detail, tone }: { title: string; value: string; detail: string; tone?: string }) {
  return <div className="metric" style={{ '--metric-tone': tone ?? 'var(--a)' } as CSSProperties}>
    <div className="metric-symbol" aria-hidden="true">↗</div><span>{title}</span><strong>{value}</strong><small>{detail}</small>
  </div>;
}

function LiveNotifications() {
  const query = useQuery({ queryKey: ['notification-counts'], queryFn: () => api<{ data: { unread: number } }>('/api/v1/notifications/counts') });
  return <Metric title="Unread notifications" value={query.isPending ? '…' : query.isError ? 'Unavailable' : String(query.data.data.unread)}
    detail={query.isError ? 'Could not load notifications' : 'From your current workspace'} tone="#a977df" />;
}

function Dashboard({ user, role }: { user: CurrentUser; role: Role }) {
  const employee = user.employee;
  const name = user.name.split(' ')[0];
  if (role === 'Employee') return <>
    <div className="hero employee-hero"><div><div className="hero-kicker">Employee workspace</div><h1>Good morning, <span>{name}</span></h1>
      <p>{employee?.designation ?? 'Your workday'}{employee?.department ? ` · ${employee.department}` : ''}</p></div>
      <div className="hero-date">{new Intl.DateTimeFormat('en-IN', { dateStyle: 'full' }).format(new Date())}</div></div>
    <div className="metrics four"><Metric title="Attendance" value="—" detail="Live summary not available" /><Metric title="Active task" value="—" detail="Task integration pending" />
      <Metric title="Work today" value="—" detail="No inferred hours" /><LiveNotifications /></div>
    <div className="dashboard-grid employee-grid"><Card title="Today's work"><Empty label="Start a work session from the attendance workflow when available." /></Card>
      <Card title="Work activity"><Empty label="Desktop activity appears here after the authorized device integration." /></Card>
      <Card title="Attendance & breaks"><Empty label="No attendance summary loaded." /></Card>
      <Card title="My tasks"><Empty label="Task assignments will be connected to the authoritative project service." /></Card></div>
  </>;
  if (role === 'Team Leader') return <>
    <div className="hero leader-hero"><div className="hero-kicker">Team Lead Dashboard</div><h1>Good morning, <span>{name}</span></h1><p>Manage your team's work, attendance and performance.</p></div>
    <div className="metrics four"><Metric title="Team members present" value="—" detail="Scoped attendance pending" tone="#27b2a0" />
      <Metric title="Active assignments" value="—" detail="Live summary pending" tone="#7cb9ef" /><Metric title="TCRs awaiting review" value="—" detail="K05 integration pending" tone="#e8ab5c" />
      <Metric title="Pending approvals" value="—" detail="Review queue available" tone="#d78a93" /></div>
    <div className="dashboard-grid leader-grid"><Card title="Team attendance (today)"><Empty label="Scoped attendance records will appear here." /></Card>
      <Card title="Team workload"><Empty label="No live team workload aggregation available." /></Card><Card title="Assignment progress"><Empty label="No live assignment summary available." /></Card>
      <Card title="Team activity"><Empty label="Activity is evidence, not a productivity score." /></Card></div>
  </>;
  if (role === 'Manager') return <>
    <div className="hero manager-hero"><div><div className="hero-kicker">Manager workspace</div><h1>Good morning, <span>{name}</span></h1><p>Your team, projects and workforce overview.</p></div></div>
    <div className="metrics four"><Metric title="Team attendance" value="—" detail="Scoped report pending" /><Metric title="Active projects" value="—" detail="Live summary pending" />
      <Metric title="Overdue tasks" value="—" detail="Live summary pending" /><Metric title="Pending approvals" value="—" detail="Open review queue" /></div>
    <div className="dashboard-grid manager-grid"><Card title="Projects overview"><Empty label="Project data will load from the authorized K04 contract." /></Card>
      <Card title="My team"><Empty label="Only assigned reporting relationships may appear here." /></Card><Card title="Team workload"><Empty label="No scoped duration aggregation available." /></Card>
      <Card title="TCR status"><Empty label="K05 approval integration pending." /></Card></div>
  </>;
  if (role === 'HR') return <>
    <div className="hero hr-hero"><div><div className="hero-kicker">Human resources</div><h1><span>HR</span> Dashboard</h1><p>Manage people, policies and workforce operations.</p></div><div className="hero-illustration" aria-hidden="true">▥</div></div>
    <div className="metrics five"><Metric title="Total employees" value="—" detail="Directory summary pending" tone="#a977df" />
      <Metric title="Active employees" value="—" detail="Live summary pending" /><Metric title="Onboarding" value="—" detail="Review queue available" tone="#d8a843" />
      <Metric title="On leave today" value="—" detail="Live summary pending" tone="#cc6a9c" /><LiveNotifications /></div>
    <div className="dashboard-grid hr-grid"><Card title="Workforce overview"><Empty label="No live workforce aggregation available." /></Card>
      <Card title="Attendance & leave trend"><Empty label="A scoped trend API is required for this chart." /></Card><Card title="Recent activity"><Empty label="No live activity feed available." /></Card>
      <Card title="Pending approvals"><Empty label="Open the approvals workflow for live requests." /></Card></div>
  </>;
  return <>
    <div className="hero admin-hero"><div><div className="hero-kicker">Administration</div><h1>Good morning, <span>{name}</span></h1><p>Organization control and security overview.</p></div></div>
    <div className="metrics four"><Metric title="Employees" value="—" detail="Live summary pending" /><Metric title="Offices" value="—" detail="Live summary pending" />
      <Metric title="Devices" value="—" detail="Live summary pending" /><LiveNotifications /></div>
    <div className="dashboard-grid admin-grid"><Card title="Organization"><Empty label="Organization management is available through authorized APIs." /></Card>
      <Card title="Security & approvals"><Empty label="No organization-wide dashboard aggregation available." /></Card>
      <Card title="Automation control"><Empty label="Automation configuration integration pending." /></Card>
      <Card title="Reports"><Empty label="Only permission-scoped reporting will be shown." /></Card></div>
  </>;
}

function ResourcePage({ item }: { item: NavItem }) {
  const query = useQuery({ queryKey: ['resource', item.endpoint], enabled: Boolean(item.endpoint), queryFn: () => api<{ data: unknown[] }>(item.endpoint!) });
  return <div className="resource-page"><div className="hero compact"><div><div className="hero-kicker">Workspace</div><h1>{item.label}</h1></div></div>
    <Card title={item.label}>{!item.endpoint ? <Empty label="This module's frontend integration is pending. No action has been simulated." />
      : query.isPending ? <p className="status">Loading authorized records…</p>
        : query.isError ? <p role="alert" className="status error">{query.error instanceof ApiError && query.error.status === 403 ? 'This workspace is not authorized for this page.' : 'Records could not be loaded.'}</p>
          : !Array.isArray(query.data.data) || query.data.data.length === 0 ? <Empty label="No records available for this workspace." />
            : <ul className="record-list">{query.data.data.map((record, index) => {
              const row = record as Record<string, unknown>;
              return <li key={String(row.id ?? index)}><strong>{String(row.title ?? row.category ?? 'Record')}</strong><small>{String(row.created_at ?? '')}</small></li>;
            })}</ul>}</Card></div>;
}

function Login({ onSuccess }: { onSuccess: () => void }) {
  const [identity, setIdentity] = useState(''); const [password, setPassword] = useState('');
  const [code, setCode] = useState(''); const [challenge, setChallenge] = useState<string | null>(null);
  const [error, setError] = useState(''); const [working, setWorking] = useState(false);
  async function submit(event: FormEvent) {
    event.preventDefault(); setWorking(true); setError('');
    try {
      if (challenge) {
        await api('/two-factor-challenge', { method: 'POST', body: JSON.stringify({ challenge_id: challenge, code }) });
      } else {
        await api('/sanctum/csrf-cookie');
        let location: { latitude: number; longitude: number; accuracy_meters: number; captured_at: string } | undefined;
        try {
          const position = await new Promise<GeolocationPosition>((resolve, reject) => navigator.geolocation.getCurrentPosition(resolve, reject, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }));
          location = { latitude: position.coords.latitude, longitude: position.coords.longitude, accuracy_meters: position.coords.accuracy, captured_at: new Date(position.timestamp).toISOString() };
        } catch { /* Backend alone determines whether an approved WFH exemption applies. */ }
        const result = await api<{ code?: string; challenge_id?: string }>('/login', { method: 'POST', body: JSON.stringify({ email: identity, password, ...(location ? { location } : {}) }) });
        if (result.code === 'mfa_required' && result.challenge_id) { setChallenge(result.challenge_id); setPassword(''); return; }
      }
      onSuccess();
    } catch (failure) {
      setError(failure instanceof ApiError ? failure.message : 'Connection failed. Check the server and try again.');
    } finally { setWorking(false); }
  }
  return <div className="login-page"><form className="login-panel" onSubmit={submit}><div className="brand-mark">E</div><h1>Welcome to EEV</h1>
    <p>{challenge ? 'Enter your authenticator code to complete sign in.' : 'Use your official email or employee ID. Location is requested for office access.'}</p>
    {!challenge ? <><label htmlFor="identity">Email or employee ID</label><input id="identity" value={identity} onChange={(event) => setIdentity(event.target.value)} autoComplete="username" required />
      <label htmlFor="password">Password</label><input id="password" type="password" value={password} onChange={(event) => setPassword(event.target.value)} autoComplete="current-password" required /></>
      : <><label htmlFor="code">Authenticator code</label><input id="code" value={code} onChange={(event) => setCode(event.target.value)} inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" required /></>}
    {error && <p className="form-error" role="alert">{error}</p>}<button className="primary-button" disabled={working}>{working ? 'Checking…' : challenge ? 'Verify code' : 'Sign in'}</button>
    {challenge && <button type="button" className="text-button" onClick={() => { setChallenge(null); setCode(''); }}>Start again</button>}</form></div>;
}

export function App() {
  const queryClient = useQueryClient(); const navigate = useNavigate();
  const [theme, setTheme] = useState<ThemeChoice>(loadTheme); const [themeOpen, setThemeOpen] = useState(false);
  const [menuOpen, setMenuOpen] = useState(false); const [switchError, setSwitchError] = useState('');
  const [logoutError, setLogoutError] = useState('');
  const [signedOut, setSignedOut] = useState(false);
  const userQuery = useQuery({ queryKey: ['me'], queryFn: currentUser });
  const user = userQuery.data; const workspace = user?.active_workspace ?? null;
  const role = roleFromWorkspace(workspace); const items = role ? navigation[role] : [];
  const style = useMemo(() => themeStyles(theme), [theme]);
  useEffect(() => { saveTheme(theme); }, [theme]);
  const changeWorkspace = useMutation({ mutationFn: switchWorkspace, onSuccess: async (active) => {
    queryClient.removeQueries({ predicate: (query) => query.queryKey[0] !== 'me' });
    queryClient.setQueryData<CurrentUser>(['me'], (previous) => previous ? { ...previous, active_workspace: active } : previous);
    await queryClient.invalidateQueries({ queryKey: ['me'] }); navigate('/'); setSwitchError(''); setMenuOpen(false);
  }, onError: () => setSwitchError('Workspace could not be changed. Please try again.') });
  async function signOut() {
    setLogoutError('');
    try {
      await logout(); queryClient.clear(); setSignedOut(true); navigate('/');
    } catch { setLogoutError('Sign out could not be confirmed. Please retry.'); }
  }
  if (signedOut) return <div style={style}><Login onSuccess={() => {
    void queryClient.fetchQuery({ queryKey: ['me'], queryFn: currentUser }).then(() => setSignedOut(false)).catch(() => setSignedOut(false));
  }} /></div>;
  if (userQuery.isPending) return <div className="app-loading" style={style}>Checking your session…</div>;
  if (userQuery.isError) {
    if (userQuery.error instanceof ApiError && userQuery.error.status === 401) return <div style={style}><Login onSuccess={() => void queryClient.invalidateQueries({ queryKey: ['me'] })} /></div>;
    return <div className="app-loading" style={style}><p role="alert">Unable to verify your session.</p><button onClick={() => void userQuery.refetch()}>Retry</button></div>;
  }
  if (!user || !role) return <div className="app-loading" style={style}><p role="alert">No authorized workspace is active.</p><button onClick={signOut}>Sign out</button></div>;
  return <div className={`app-shell role-${role.toLowerCase().replace(' ', '-')}`} style={style}>
    <button className="mobile-menu" aria-label="Open navigation" aria-expanded={menuOpen} onClick={() => setMenuOpen(!menuOpen)}>☰</button>
    <aside className={`sidebar ${menuOpen ? 'open' : ''}`}><div className="brand"><span className="brand-mark">E</span><span><strong>EEV</strong><small>Workforce Portal</small></span></div>
      <div className="sidebar-caption">{role} workspace</div>
      <nav aria-label="Main navigation">{items.map((item) => <NavLink key={item.path} to={item.path} end={item.path === '/'} onClick={() => setMenuOpen(false)}
        className={({ isActive }) => `nav-item ${isActive ? 'active' : ''}`}><span className="nav-icon" aria-hidden="true">{item.icon}</span>{item.label}</NavLink>)}</nav>
      <div className="sidebar-footer"><span className="avatar">{user.name.slice(0, 2).toUpperCase()}</span><span><strong>{user.name}</strong><small>{user.employee?.employee_number ?? role}</small></span></div>
    </aside>
    <div className="main-column"><header className="topbar"><div className="topbar-title"><strong>{role === 'HR' ? 'People & culture' : role === 'Admin' ? 'Organization control' : 'Workforce management'}</strong><small>EEV Workforce Portal</small></div>
      <div className="topbar-actions"><label className="workspace-label" htmlFor="workspace">Workspace</label><select id="workspace" value={workspace!.id} disabled={changeWorkspace.isPending}
        onChange={(event) => changeWorkspace.mutate(Number(event.target.value))}>{user.workspaces.map((choice) => <option key={choice.id} value={choice.id}>{choice.name}</option>)}</select>
        <button className="icon-button" type="button" aria-label="Customize theme" onClick={() => setThemeOpen(true)}>◐</button>
        <button className="signout-button" type="button" onClick={signOut}>Sign out</button></div></header>
      {(switchError || logoutError) && <p className="inline-error" role="alert">{switchError || logoutError}</p>}
      <main className="content-panel"><Routes><Route path="/" element={<Dashboard user={user} role={role} />} />
        {items.filter((item) => item.path !== '/').map((item) => <Route key={item.path} path={item.path} element={<ResourcePage item={item} />} />)}
        <Route path="*" element={<Card title="Page unavailable"><Empty label="This page is not part of the active workspace." /></Card>} /></Routes></main>
    </div>
    {themeOpen && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) setThemeOpen(false); }}><div className="theme-dialog" role="dialog" aria-modal="true" aria-labelledby="theme-heading">
      <div className="dialog-top"><div><h2 id="theme-heading">Customize your workspace</h2><p>{backgrounds.length * glass.length} background and glass combinations</p></div><button className="icon-button" aria-label="Close theme selector" onClick={() => setThemeOpen(false)}>×</button></div>
      <h3>Background</h3><div className="theme-options">{backgrounds.map((choice, index) => <button key={choice.name} aria-pressed={theme.background === index}
        onClick={() => setTheme({ ...theme, background: index })}><span className="swatch" style={{ background: `radial-gradient(circle at 80% 80%,${choice.glow},transparent 60%),linear-gradient(135deg,${choice.wash},${choice.base})` }} />{choice.name}</button>)}</div>
      <h3>Glass treatment</h3><div className="theme-options">{glass.map((choice, index) => <button key={choice.name} aria-pressed={theme.glass === index}
        onClick={() => setTheme({ ...theme, glass: index })}><span className="swatch" style={{ background: choice.card }} />{choice.name}</button>)}</div>
    </div></div>}
  </div>;
}
