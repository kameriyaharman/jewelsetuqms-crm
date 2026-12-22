import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from './auth';
import { Avatar, Icon } from './ui';
import { flushQueue, queue } from './api';

function menuFor(role, flags, c) {
  switch (role) {
    case 'super_admin': return [
      ['_', 'My Work'], ['dashboard', 'Dashboard', 'grid'], ['tasks', 'My Tasks', 'check', c.tasks, c.overdue], ['chat', 'Team Chat', 'chat', c.chat],
      ['_', 'Team Tasks'], ['team-tasks', 'Team Tasks & Workload', 'users'], ['requests', 'QC Requests', 'inbox', c.requests], ['import', 'Import Excel', 'upload'], ['jobs', 'QC Jobs & Assign', 'clip'], ['proxy-excel', 'Bulk QC Done (Excel)', 'check'], ['schedule', 'QC Schedule', 'cal'],
      ['_', 'Inbox / Alerts'], ['notifications', 'Alerts & Notifications', 'bell', c.unread],
      ['_', 'Reviews / Approvals'], ['review', 'Pending Review', 'eye', c.review], ['approvals', 'Holds & Concessions', 'pause', c.approvals], ['gallery', 'Issues Gallery', 'camera'],
      ['_', 'Reports / Dashboards'], ['reports', 'Reports', 'file'], ['analytics', 'Analytics', 'chart'], ['attendance', 'HR Attendance & Payroll', 'clock'],
      ['_', 'Admin'], ['clients', 'Clients', 'building'], ['vendors', 'Vendors', 'factory'], ['mapping', 'Client–Vendor Mapping', 'link'], ['manuals', 'QC Manuals', 'book'], ['team', 'Team', 'users'], ['settings', 'Settings', 'cog']];
    case 'back_office': return [
      ['_', 'My Work'], ['dashboard', 'Dashboard', 'grid'], ['tasks', 'My Tasks', 'check', c.tasks, c.overdue], ['chat', 'Team Chat', 'chat', c.chat],
      ['_', 'Team Tasks'], ['team-tasks', 'Team Tasks & Workload', 'users'], ['requests', 'QC Requests', 'inbox', c.requests], ['request/new', 'New QC Request', 'plus'], ['import', 'Import Excel', 'upload'], ['jobs', 'QC Jobs', 'clip'], ['proxy-excel', 'Bulk QC Done (Excel)', 'check'], ['schedule', 'QC Schedule', 'cal'],
      ['_', 'Inbox / Alerts'], ['notifications', 'Alerts & Notifications', 'bell', c.unread],
      ['_', 'Reports / Dashboards'], ['gallery', 'Issues Gallery', 'camera'], ['reports', 'Reports', 'file'], ['analytics', 'Analytics', 'chart'], ['attendance', 'HR Attendance & Payroll', 'clock'],
      ['_', 'Admin'], ['clients', 'Clients', 'building'], ['vendors', 'Vendors', 'factory'], ['manuals', 'QC Manuals', 'book'], ['team', 'Team', 'users'], ['settings', 'Masters', 'cog']];
    case 'qc_manager': return [
      ['_', 'My Work'], ['dashboard', 'Dashboard', 'grid'], ['tasks', 'My Tasks', 'check', c.tasks, c.overdue], ['chat', 'Team Chat', 'chat', c.chat],
      ['_', 'Team Tasks'], ['team-tasks', 'Team Tasks & Workload', 'users'], ['requests', 'QC Requests', 'inbox'], ['jobs', 'QC Jobs & Assign', 'clip'], ['schedule', 'QC Schedule', 'cal'],
      ['_', 'Inbox / Alerts'], ['notifications', 'Alerts & Notifications', 'bell', c.unread],
      ['_', 'Reviews / Approvals'], ['review', 'Pending Review', 'eye', c.review], ['approvals', 'Holds & Concessions', 'pause', c.approvals], ['gallery', 'Issues Gallery', 'camera'],
      ['_', 'Reports / Dashboards'], ['reports', 'Reports', 'file'], ['analytics', 'Analytics', 'chart'], ['attendance', 'HR Attendance & Payroll', 'clock'],
      ['_', 'Admin'], ['vendors', 'Vendors', 'factory'], ['manuals', 'QC Manuals', 'book'], ['team', 'Team', 'users'], ['settings', 'Masters', 'cog']];
    case 'client': return [['client', 'Dashboard', 'grid'], ['requests', 'QC Requests', 'inbox'], ...(flags.enable_client_qc_request ? [['request/new', 'Request QC', 'plus'], ['import', 'Bulk SKU Upload (Excel)', 'upload']] : []),
      ['vendors', 'My Vendors', 'factory'], ['schedule', 'QC Schedule', 'cal'], ['approvals', 'Approvals', 'check', c.approvals], ['gallery', 'Issues Gallery', 'camera'], ['reports', 'Reports', 'file'], ['analytics', 'Analytics', 'chart'], ['manuals', 'QC Manuals & Instructions', 'book']];
    case 'vendor': return [['vendor', 'Dashboard', 'grid'], ...(flags.enable_vendor_qc_request ? [['request/new', 'New QC Request', 'plus'], ['import', 'Bulk Excel Request', 'upload']] : []),
      ['requests', 'My QC Requests', 'inbox'], ['schedule', 'Schedule', 'cal'], ['approvals', 'Hold Approvals', 'check', c.approvals], ['gallery', 'Issues Gallery', 'camera'], ['reports', 'Reports', 'file'], ['analytics', 'Analytics', 'chart'], ['manuals', 'QC Manuals & Instructions', 'book'], ['profile', 'Profile', 'user']];
    default: return [];
  }
}

export function Shell() {
  const { me, logout } = useAuth(); const u = me.user; const loc = useLocation(); const nav = useNavigate();
  // the mobile menu is driven by one body class (the burger lives in each Page header) — open and close it the same way
  const setOpen = (v) => document.body.classList.toggle('nav-open', typeof v === 'function' ? v(document.body.classList.contains('nav-open')) : !!v);
  const close = () => document.body.classList.remove('nav-open');
  useEffect(() => { close(); }, [loc.pathname, loc.search]);
  useEffect(() => { const k = (e) => { if (e.key === 'Escape') close(); }; window.addEventListener('keydown', k); window.__closeNav = () => { const o = document.body.classList.contains('nav-open'); close(); return o; };
    return () => { window.removeEventListener('keydown', k); close(); }; }, []);
  const portal = u.role === 'client' ? 'CLIENT PORTAL' : u.role === 'vendor' ? 'VENDOR PORTAL' : 'INTERNAL PORTAL';
  return <div className="shell">
    <aside className="side">
      <Link className="brand" to="/"><img src={import.meta.env.BASE_URL + 'img/mark-t.png'} alt="" /><span><b>JEWELSETU</b><small>Q-TRACK · QC SYSTEM</small></span></Link>
      <div className="portal-tag">{portal}</div>
      <nav onClick={(e) => { if (e.target.closest('a')) close(); }}>{menuFor(u.role, me.flags, me.counts || {}).map((m, i) => m[0] === '_' ? <div key={i} className="nav-h">{m[1]}</div> :
        <NavLink key={m[0]} to={'/' + m[0]} className={({ isActive }) => (isActive ? 'on' : '')}><Icon n={m[2]} /><span>{m[1]}</span>{m[3] ? <em className={m[4] ? 'red' : ''} title={m[4] ? m[4] + ' overdue' : ''}>{m[3]}</em> : null}</NavLink>)}</nav>
      <div className="me"><Link to="/profile" onClick={close} title="My profile & photo" style={{ display: 'contents', color: 'inherit' }}><Avatar name={u.name} photo={u.photo} className="av" /><div><b>{u.name}</b><small>{u.role_label} · {u.org}</small></div></Link>
        <a href="#" title="Logout" onClick={async (e) => { e.preventDefault(); await logout(); nav('/login'); }}><Icon n="logout" /></a></div>
    </aside>
    <main className="main"><Outlet context={{ setOpen }} /></main>
    <div className="scrim" onClick={close} />
  </div>;
}

/** page header + content wrapper for desktop portals */
export function Page({ title, sub, actions, children }) {
  const { me } = useAuth();
  useEffect(() => { document.title = title + ' · JEWELSETU Q-TRACK'; }, [title]);
  return <>
    <header className="top">
      <button className="burger" onClick={() => document.body.classList.toggle('nav-open')}><Icon n="menu" /></button>
      <div><h1>{title}</h1>{sub ? <p className="sub">{sub}</p> : null}</div>
      <div className="top-r">{actions}<Link className="bell" to="/notifications"><Icon n="bell" />{me?.counts?.unread ? <i>{me.counts.unread}</i> : null}</Link></div>
    </header>
    <div className="content">{children}</div>
  </>;
}

/* ---------- inspector mobile shell ---------- */
export function MShell() {
  const { me } = useAuth(); const loc = useLocation();
  const [online, setOnline] = useState(navigator.onLine); const [qn, setQn] = useState(queue.all().length);
  useEffect(() => {
    document.body.classList.add('mob');
    const on = () => { setOnline(navigator.onLine); if (navigator.onLine) flushQueue(); };
    const qq = () => setQn(queue.all().length);
    window.addEventListener('online', on); window.addEventListener('offline', on); window.addEventListener('qt-queue', qq);
    flushQueue();
    return () => { document.body.classList.remove('mob'); window.removeEventListener('online', on); window.removeEventListener('offline', on); window.removeEventListener('qt-queue', qq); };
  }, []);
  useEffect(() => { document.body.classList.toggle('offline', !online); }, [online]);
  const P = loc.pathname; const tab = ['history', 'tasks', 'chat', 'alerts', 'profile'].find((k) => P.startsWith('/app/' + k)) || 'home';
  const c = me?.counts || {}; const unread = c.unread || 0;
  return <div className="mapp">
    <Outlet context={{ online, qn }} />
    <nav className={'mtabs n' + (me?.flags?.inspector_new_job ? 6 : 5)}>
      <Link to="/app" className={tab === 'home' ? 'on' : ''}><Icon n="home" />Home</Link>
      <Link to="/app/history" className={tab === 'history' ? 'on' : ''}><Icon n="clip" />My QC</Link>
      <Link to="/app/tasks" className={tab === 'tasks' ? 'on' : ''}><Icon n="check" />Tasks{c.tasks ? <i className={c.overdue ? '' : 'blue'}>{c.tasks}</i> : null}</Link>
      {me?.flags?.inspector_new_job ? <Link to="/app/new" className="scanbtn"><Icon n="plus" />New QC</Link> : null}
      <Link to="/app/chat" className={tab === 'chat' ? 'on' : ''}><Icon n="chat" />Chat{c.chat ? <i>{c.chat}</i> : null}</Link>
      <Link to="/app/alerts" className={tab === 'alerts' ? 'on' : ''}><Icon n="bell" />Alerts{unread ? <i>{unread}</i> : null}</Link>
    </nav>
  </div>;
}
/** Super Admin full-report editor: same inspection form, centred, no inspector tabs. */
export function EShell() {
  useEffect(() => { document.body.classList.add('mob'); return () => document.body.classList.remove('mob'); }, []);
  return <div className="mapp eshell"><Outlet context={{ online: true, qn: 0 }} /></div>;
}
export function MPage({ title, back, right, children }) {
  const nav = useNavigate(); const { me } = useAuth();
  useEffect(() => { document.title = title + ' · Q-TRACK Inspector'; }, [title]);
  return <>
    <header className="mtop">
      {back ? <a className="mback" href="#" onClick={(e) => { e.preventDefault(); nav(back); }}>‹</a> : <img src={import.meta.env.BASE_URL + 'img/mark-t.png'} className="mlogo" alt="" />}
      <div className="mtitle">{title}</div>
      <div className="mright">{right}<span className={'net' + (navigator.onLine ? '' : ' off')}>●</span>{!back && me?.user && <Link to="/app/profile" className="mprof" title="Profile"><Avatar name={me.user.name} photo={me.user.photo} size={28} /></Link>}</div>
    </header>
    <div className="mbody">{children}</div>
  </>;
}
