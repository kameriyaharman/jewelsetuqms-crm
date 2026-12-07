import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { MPage, Page } from '../app/Layout';
import { fileUrl, post, upload } from '../app/api';
import { useAuth } from '../app/auth';
import { Avatar, Empty, Icon, Loader, Modal, Sel, Spinner, useAction, useApi, useToast } from '../app/ui';
import { compressImage, fdate, fdt, today } from '../app/util';
import { JobThread } from './Chat';

export const PRI = { HIGH: ['High', 'b-fail'], MEDIUM: ['Medium', 'b-pending'], LOW: ['Low', 'b-draft'] };
export const TST = { PENDING: ['Pending', 'b-draft'], IN_PROGRESS: ['In Progress', 'b-conditional'], ON_HOLD: ['On Hold', 'b-pending'], COMPLETED: ['Completed', 'b-pass'] };
export const LV = { FREE: ['Free', 'lv-free'], NORMAL: ['Normal', 'lv-norm'], HIGH: ['High load', 'lv-high'], OVERLOADED: ['Overloaded', 'lv-over'], LEAVE: ['On leave', 'lv-leave'] };
const BUCKETS = [['overdue', 'Overdue'], ['today', 'Today'], ['upcoming', 'Upcoming'], ['completed', 'Completed']];
const hm = (m) => `${Math.floor((m || 0) / 60)}h ${String((m || 0) % 60).padStart(2, '0')}m`;
const tm = (s) => (s ? new Date(s.replace(' ', 'T')).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '—');
/** photos are shrunk before upload (field data is slow); other files go as they are */
export async function packFile(f) {
  if (!f.type.startsWith('image/') || f.type === 'image/gif') return f;
  try { const b = await (await fetch(await compressImage(f))).blob(); return new File([b], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }); } catch { return f; }
}
const B = ({ c, children }) => <span className={'badge ' + c}>{children}</span>;
export const Lv = ({ l }) => <span className={'lv ' + (LV[l] || LV.NORMAL)[1]}>{(LV[l] || LV.NORMAL)[0]}</span>;

/** One task row (desktop + app). */
export function TaskRow({ t, onOpen, who }) {
  const tag = [t.client_code, t.vendor_name, t.po_no && 'PO ' + t.po_no, t.sku, t.job_no].filter(Boolean);
  return <a href="#" className={'trow' + (t.overdue ? ' od' : '') + (t.status === 'COMPLETED' ? ' dn' : '')} onClick={(e) => { e.preventDefault(); onOpen(t); }}>
    <span className={'tdot p-' + t.priority} />
    <div className="tmain"><b>{t.title}</b>
      <small>{t.task_no} · {t.type_label}{tag.length ? ' · ' + tag.join(' · ') : ''}</small>
      {who && <small className="twho"><Avatar name={t.assignee || '—'} size={16} /> {t.assignee || 'Unassigned'}{t.assigner && t.assigner !== t.assignee ? <> · by {t.assigner}</> : null}</small>}</div>
    <div className="tside">{t.overdue ? <B c="b-fail">OVERDUE</B> : <B c={TST[t.status][1]}>{TST[t.status][0]}</B>}
      <small>{t.due_date ? (t.due_date === today() ? 'Due today' : 'Due ' + fdate(t.due_date, 'd M')) : 'No due date'}{+t.comments ? ` · 💬 ${t.comments}` : ''}</small></div>
  </a>;
}
/** Tasks grouped Overdue / Today / Upcoming / Completed. */
export function Grouped({ items, onOpen, who, only }) {
  const g = useMemo(() => { const o = {}; items.forEach((t) => (o[t.bucket] = o[t.bucket] || []).push(t)); return o; }, [items]);
  if (!items.length) return <Empty>No tasks here. 🎉</Empty>;
  return BUCKETS.filter(([k]) => !only || only === k).map(([k, l]) => g[k]?.length ? <div key={k} className={'tgrp g-' + k}><h3>{l} <em>{g[k].length}</em></h3>{g[k].map((t) => <TaskRow key={t.id} t={t} onOpen={onOpen} who={who} />)}</div> : null);
}

/** Create / edit form — extra fields change with the task type. */
export function TaskForm({ meta, init, onClose, onSaved, mobile }) {
  const [f, setF] = useState(() => ({ type: 'GENERAL', priority: 'MEDIUM', due_date: today(), assignee_id: meta.me, extra: {}, ...init, extra: { ...(init?.extra || {}) } }));
  const set = (k, v) => setF((x) => ({ ...x, [k]: v })); const { run, busy } = useAction();
  const type = meta.types.find((t) => t.key === f.type) || meta.types[0];
  const jobs = meta.jobs.filter((j) => (!f.vendor_id || +j.vendor_id === +f.vendor_id) && (!f.client_id || +j.client_id === +f.client_id));
  const people = [...meta.people].sort((a, b) => (a.level === 'LEAVE') - (b.level === 'LEAVE') || a.score - b.score);
  const sel = meta.people.find((p) => +p.id === +f.assignee_id);
  const save = async (e) => { e.preventDefault(); const r = await run(() => post('tasks/save', f)); if (r) onSaved(r.id); };
  return <form onSubmit={save} className="tform">
    <div className="tf2"><div className="f"><label>Task type</label><Sel value={f.type} onChange={(v) => set('type', v)} options={meta.types.map((t) => [t.key, t.label])} /></div>
      <div className="f"><label>Priority</label><div className="seg">{Object.entries(PRI).map(([k, [l]]) => <button type="button" key={k} className={(f.priority === k ? 'on ' : '') + 'p-' + k} onClick={() => set('priority', k)}>{l}</button>)}</div></div></div>
    <div className="f"><label>Title *</label><input required value={f.title || ''} onChange={(e) => set('title', e.target.value)} placeholder={{ CAPA: 'e.g. CAPA — plating peel-off on lot 2', SAMPLE_PICKUP: 'e.g. Collect 5 new design samples', QC_FOLLOWUP: 'e.g. Re-check rejected pcs after rework' }[f.type] || 'What needs to be done?'} /></div>
    <div className="f"><label>Description</label><textarea rows={mobile ? 2 : 3} value={f.description || ''} onChange={(e) => set('description', e.target.value)} /></div>
    {type.fields.length > 0 && <div className="tx-box"><small className="muted">{type.label} details</small><div className="tf2">{type.fields.map((x) => <div key={x.k} className={'f' + (x.t === 'textarea' ? ' wide' : '')}><label>{x.l}</label>
      {x.t === 'textarea' ? <textarea rows={2} value={f.extra[x.k] || ''} onChange={(e) => set('extra', { ...f.extra, [x.k]: e.target.value })} />
        : x.t === 'select' ? <Sel value={f.extra[x.k] || ''} onChange={(v) => set('extra', { ...f.extra, [x.k]: v })} options={x.o} blank="—" />
          : <input type={x.t} value={f.extra[x.k] || ''} placeholder={x.ph || ''} onChange={(e) => set('extra', { ...f.extra, [x.k]: e.target.value })} />}</div>)}</div></div>}
    <div className="tf2">
      {meta.manage ? <div className="f"><label>Assign to</label><Sel value={f.assignee_id} onChange={(v) => set('assignee_id', +v)} options={people.map((p) => [p.id, `${p.name}${p.level ? ' — ' + LV[p.level][0] : ''}${p.active !== undefined ? ` (${p.active} tasks · ${p.open_skus} SKUs)` : ''}`])} />
        {sel?.level && <small className="muted">{sel.name}: <Lv l={sel.level} /> {sel.active} open tasks · {sel.open_skus} open SKUs · {sel.jobs_today} jobs today · {sel.visits_today} visits today</small>}</div>
        : <div className="f"><label>Assign to</label><input disabled value="Me" /></div>}
      <div className="f"><label>Due date</label><input type="date" value={f.due_date || ''} onChange={(e) => set('due_date', e.target.value)} /></div></div>
    <div className="tx-box"><small className="muted">Tag to (optional) — task then shows on that vendor / client / job view</small><div className="tf2">
      <div className="f"><label>Client</label><Sel value={f.client_id || ''} onChange={(v) => set('client_id', v)} options={meta.clients.map((c) => [c.id, c.code + ' · ' + c.name])} blank="—" /></div>
      <div className="f"><label>Vendor</label><Sel value={f.vendor_id || ''} onChange={(v) => set('vendor_id', v)} options={meta.vendors.map((c) => [c.id, c.name])} blank="—" /></div>
      {(type.job || f.job_id) && <div className="f"><label>QC Job</label><Sel value={f.job_id || ''} onChange={(v) => { const j = meta.jobs.find((x) => +x.id === +v); setF((x) => ({ ...x, job_id: v, ...(j ? { vendor_id: j.vendor_id, client_id: j.client_id, po_no: j.po_no } : {}) })); }} options={jobs.map((j) => [j.id, `${j.no} · PO ${j.po_no} · ${j.vendor}`])} blank="— not linked —" /></div>}
      <div className="f"><label>PO no.</label><input value={f.po_no || ''} onChange={(e) => set('po_no', e.target.value)} /></div>
      <div className="f"><label>SKU / design</label><input value={f.sku || ''} onChange={(e) => set('sku', e.target.value)} /></div></div></div>
    <div className="row-end"><button type="button" className="btn" onClick={onClose}>Cancel</button><button className="btn pri" disabled={busy}>{f.id ? 'Save changes' : 'Create task'}</button></div>
  </form>;
}

/** Full task with status buttons and the comment / activity thread. */
export function TaskView({ id, meta, onChanged, onEdit, mobile }) {
  const q = useApi('tasks/one', { id }); const { run, busy } = useAction(); const toast = useToast();
  const [txt, setTxt] = useState(''); const [hold, setHold] = useState(false); const fileRef = useRef(); const end = useRef();
  useEffect(() => { end.current?.scrollIntoView({ block: 'nearest' }); }, [q.data]);
  const st = async (status, note) => { if (await run(() => post('tasks/status', { id, status, note }))) { q.reload(); onChanged?.(); setHold(false); } };
  const send = async (files) => {
    if (!txt.trim() && !files?.length) return; const fd = new FormData(); fd.append('id', id); fd.append('text', txt);
    for (const f of files || []) fd.append('files[]', await packFile(f));
    try { await upload('tasks/comment', fd); setTxt(''); q.reload(); onChanged?.(); } catch (e) { toast(e.message, 'err'); }
  };
  return <Loader q={q}>{({ task: t, activity, can_edit, can_status, job }) => {
    const type = meta?.types.find((x) => x.key === t.type);
    return <div className={'tview' + (mobile ? ' mob' : '')}>
      <div className="tv-h"><div><small className="muted">{t.task_no} · {t.type_label}</small><h2>{t.title}</h2>
        <div className="tv-b"><B c={PRI[t.priority][1]}>{PRI[t.priority][0]} priority</B> {t.overdue ? <B c="b-fail">OVERDUE</B> : null} <B c={TST[t.status][1]}>{TST[t.status][0]}</B></div></div>
        {can_edit && onEdit && <button className="btn sm" onClick={() => onEdit(t)}>Edit</button>}</div>
      {can_status && <div className="tv-act">{t.status !== 'IN_PROGRESS' && t.status !== 'COMPLETED' && <button className="btn pri sm" disabled={busy} onClick={() => st('IN_PROGRESS')}>▶ Start</button>}
        {t.status !== 'COMPLETED' && <button className="btn gold sm" disabled={busy} onClick={() => st('COMPLETED')}>✔ Mark completed</button>}
        {t.status !== 'ON_HOLD' && t.status !== 'COMPLETED' && <button className="btn sm" disabled={busy} onClick={() => setHold(true)}>⏸ On hold</button>}
        {t.status === 'COMPLETED' && <button className="btn sm" disabled={busy} onClick={() => st('PENDING')}>↺ Re-open</button>}</div>}
      {hold && <form className="tv-hold" onSubmit={(e) => { e.preventDefault(); st('ON_HOLD', e.target.note.value); }}><input type="text" name="note" required placeholder="Why on hold? (e.g. factory closed, waiting for samples)" autoFocus /><button className="btn sm pri">Save</button><button type="button" className="btn sm" onClick={() => setHold(false)}>✕</button></form>}
      <div className="kv tv-kv">
        <div><small>Assigned to</small><b>{t.assignee || '—'}</b></div><div><small>Assigned by</small><b>{t.assigner || '—'}</b></div>
        <div><small>Due</small><b className={t.overdue ? 'red' : ''}>{t.due_date ? fdate(t.due_date) : '—'}</b></div><div><small>Time spent</small><b>{hm(+t.minutes + (t.started_at ? Math.round((Date.now() - new Date(t.started_at.replace(' ', 'T'))) / 60000) : 0))}{t.started_at ? ' ⏱' : ''}</b></div>
        {t.client_code && <div><small>Client</small><b>{t.client_code} · {t.client_name}</b></div>}{t.vendor_name && <div><small>Vendor</small><b>{t.vendor_name}</b></div>}
        {t.po_no && <div><small>PO</small><b>{t.po_no}</b></div>}{t.sku && <div><small>SKU</small><b>{t.sku}</b></div>}
        {job && <div><small>QC Job</small><b>{mobile ? <Link to={'/app/job/' + job.id}>{job.job_no || job.req_no}</Link> : <Link to={'/request/' + job.id}>{job.job_no || job.req_no}</Link>}</b></div>}
        {type?.fields.filter((x) => t.extra[x.k]).map((x) => <div key={x.k}><small>{x.l}</small><b>{x.t === 'date' ? fdate(t.extra[x.k]) : t.extra[x.k]}</b></div>)}</div>
      {t.description && <p className="tv-desc">{t.description}</p>}
      <h3 className="tv-th">Comments & activity</h3>
      <div className="thread">{activity.map((a) => a.kind === 'comment' ? <div key={a.id} className="cm"><Avatar name={a.name || '?'} size={28} /><div><b>{a.name}</b> <small>{fdt(a.created_at)}</small>
        {a.text && <p>{a.text}</p>}{a.file_path && (/\.(jpe?g|png|webp)$/i.test(a.file_path) ? <a href={fileUrl(a.file_path)} target="_blank" rel="noreferrer"><img className="cm-img" src={fileUrl(a.file_path)} alt="" /></a> : <a className="cm-file" href={fileUrl(a.file_path, 1)}>📎 {a.file_name}</a>)}</div></div>
        : <div key={a.id} className="ev"><span>•</span> {a.text} <small>— {a.name || 'System'}, {fdt(a.created_at)}</small></div>)}<div ref={end} /></div>
      <form className="cbox" onSubmit={(e) => { e.preventDefault(); send(); }}>
        <input type="file" ref={fileRef} multiple hidden accept="image/*,.pdf,.xlsx,.xls,.csv,.doc,.docx" onChange={(e) => { send([...e.target.files]); e.target.value = ''; }} />
        <button type="button" className="btn sm ghost" title="Attach photo / file" onClick={() => fileRef.current.click()}>📎</button>
        <input type="text" value={txt} onChange={(e) => setTxt(e.target.value)} placeholder="Write a comment…" /><button className="btn pri sm">Send</button></form>
    </div>;
  }}</Loader>;
}

/** Desktop: My Work → My Tasks (assigned to me / assigned by me). */
export default function MyTasks() {
  const { id } = useParams(); const nav = useNavigate(); const { refresh } = useAuth();
  const meta = useApi('tasks/meta'); const [scope, setScope] = useState('mine'); const [qs, setQs] = useState(''); const [only, setOnly] = useState('');
  const q = useApi('tasks', { scope, q: qs || undefined }); const [form, setForm] = useState(null);
  const open = (t) => nav('/tasks/' + t.id); const changed = () => { q.reload(); refresh(); };
  return <Page title="My Tasks" sub="My Work — everything assigned to you, grouped by Overdue / Today / Upcoming / Completed"
    actions={<button className="btn pri" onClick={() => setForm({})}><Icon n="plus" /> New task</button>}>
    <div className="card"><div className="filters" style={{ margin: 0 }}>
      <div className="tabs" style={{ margin: 0 }}>{[['mine', 'Assigned to me'], ['byme', 'Assigned by me']].map(([k, l]) => <a key={k} href="#" className={scope === k ? 'on' : ''} onClick={(e) => { e.preventDefault(); setScope(k); }}>{l}</a>)}</div>
      <input placeholder="Search task, PO, SKU…" value={qs} onChange={(e) => setQs(e.target.value)} style={{ maxWidth: 240 }} />
      {q.data && <div className="tcnt">{BUCKETS.map(([k, l]) => <a key={k} href="#" className={'c-' + k + (only === k ? ' on' : '')} onClick={(e) => { e.preventDefault(); setOnly(only === k ? '' : k); }}><b>{q.data.counts[k]}</b>{l}</a>)}</div>}</div></div>
    <div className="card"><Loader q={q}>{(d) => <Grouped items={d.items} onOpen={open} who={scope === 'byme'} only={only} />}</Loader></div>
    <Modal open={!!id} wide title="Task" onClose={() => nav('/tasks')}>{id && meta.data && <TaskView id={id} meta={meta.data} onChanged={changed} onEdit={(t) => setForm(t)} />}</Modal>
    <Modal open={!!form} wide title={form?.id ? 'Edit task' : 'New task'} onClose={() => setForm(null)}>{form && meta.data && <TaskForm meta={meta.data} init={form} onClose={() => setForm(null)} onSaved={(nid) => { setForm(null); changed(); nav('/tasks/' + nid); }} />}</Modal>
  </Page>;
}

/** Desktop: Team Tasks — workload board, person switcher and a 360° view (person / vendor / client → jobs + tasks + time log). */
export function TeamTasks() {
  const { id } = useParams(); const nav = useNavigate(); const { refresh } = useAuth();
  const meta = useApi('tasks/meta'); const [user, setUser] = useState(''); const [vendor, setVendor] = useState(''); const [client, setClient] = useState('');
  const [f, setF] = useState({ status: '', priority: '', type: '', q: '' }); const [form, setForm] = useState(null); const [view, setView] = useState('tasks');
  const hub = user || vendor || client;
  const q = useApi(hub ? 'team/hub' : 'tasks', hub ? { user, vendor, client } : { scope: 'all', ...f });
  const changed = () => { q.reload(); meta.reload(); refresh(); };
  const filt = (items) => items.filter((t) => (!f.status || t.status === f.status) && (!f.priority || t.priority === f.priority) && (!f.type || t.type === f.type) && (!f.q || (t.title + t.task_no + (t.po_no || '') + (t.sku || '')).toLowerCase().includes(f.q.toLowerCase())));
  return <Page title="Team Tasks & Workload" sub="Who is free, who is overloaded — assign, follow up and see one person, vendor or client at a glance"
    actions={<button className="btn pri" onClick={() => setForm({ assignee_id: user ? +user : undefined, vendor_id: vendor || undefined, client_id: client || undefined })}><Icon n="plus" /> Assign task</button>}>
    <Loader q={meta}>{(M) => <>
      <div className="wl-grid">{M.people.map((p) => <a key={p.id} href="#" className={'wl ' + LV[p.level][1] + (+user === +p.id ? ' on' : '')} onClick={(e) => { e.preventDefault(); setVendor(''); setClient(''); setUser(+user === +p.id ? '' : String(p.id)); }}>
        <div className="wl-h"><Avatar name={p.name} size={30} /><div><b>{p.name}</b><small>{p.designation || p.role.replace('_', ' ')}{p.onsite ? ' · 📍 on-site' : ''}</small></div><Lv l={p.level} /></div>
        <div className="wl-m"><span><b>{p.active}</b>tasks</span><span className={p.overdue ? 'red' : ''}><b>{p.overdue}</b>overdue</span><span><b>{p.open_skus}</b>open SKUs</span><span><b>{p.jobs_today}</b>jobs today</span><span><b>{p.visits_today}</b>visits</span><span><b>{hm(p.hours_today)}</b>today</span></div>
        <button className="btn sm wl-as" onClick={(e) => { e.preventDefault(); e.stopPropagation(); setForm({ assignee_id: p.id }); }}>+ Assign</button></a>)}</div>
      <div className="card"><div className="filters" style={{ margin: 0 }}>
        <div><label>Person</label><Sel value={user} onChange={(v) => { setUser(v); setVendor(''); setClient(''); }} options={M.people.map((p) => [p.id, p.name])} blank="Whole team" /></div>
        <div><label>Vendor</label><Sel value={vendor} onChange={(v) => { setVendor(v); setUser(''); setClient(''); }} options={M.vendors.map((p) => [p.id, p.name])} blank="All vendors" /></div>
        <div><label>Client</label><Sel value={client} onChange={(v) => { setClient(v); setUser(''); setVendor(''); }} options={M.clients.map((p) => [p.id, p.code + ' · ' + p.name])} blank="All clients" /></div>
        <div><label>Status</label><Sel value={f.status} onChange={(v) => setF({ ...f, status: v })} options={Object.entries(TST).map(([k, [l]]) => [k, l])} blank="Any" /></div>
        <div><label>Priority</label><Sel value={f.priority} onChange={(v) => setF({ ...f, priority: v })} options={Object.entries(PRI).map(([k, [l]]) => [k, l])} blank="Any" /></div>
        <div><label>Type</label><Sel value={f.type} onChange={(v) => setF({ ...f, type: v })} options={M.types.map((t) => [t.key, t.label])} blank="Any" /></div>
        <div><label>Search</label><input value={f.q} onChange={(e) => setF({ ...f, q: e.target.value })} placeholder="Title, PO, SKU" /></div></div></div>
      <Loader q={q}>{(d) => hub ? !d.tasks ? <Spinner /> : <>
        {d.person && <div className="card hub-h"><Avatar name={d.person.name} size={44} /><div><h2>{d.person.name} <Lv l={d.person.level} /></h2><small className="muted">{d.person.active} open tasks · {d.person.overdue} overdue · {d.person.open_skus} open SKUs · {d.person.jobs_today} jobs & {d.person.visits_today} visits today · {hm(d.person.hours_today)} on duty today{d.person.leave ? ' · ' + d.person.leave : ''}</small></div>
          <button className="btn sm" onClick={async () => { const r = await post('chat/start', { users: [d.person.id] }); nav('/chat/' + r.id); }}>💬 Message</button></div>}
        {(d.vendor || d.client) && <div className="card hub-h"><Icon n={d.vendor ? 'factory' : 'building'} /><div><h2>{d.vendor ? d.vendor.name : d.client.code + ' · ' + d.client.name}</h2><small className="muted">{d.jobs.length} QC jobs · {d.tasks.length} tasks · {d.log.length} days with visits / activity (last 7 days)</small></div></div>}
        <div className="tabs">{[['tasks', `Tasks (${filt(d.tasks).length})`], ['jobs', `QC Jobs (${d.jobs.length})`], ['log', 'Time log']].map(([k, l]) => <a key={k} href="#" className={view === k ? 'on' : ''} onClick={(e) => { e.preventDefault(); setView(k); }}>{l}</a>)}</div>
        {view === 'tasks' && <div className="card"><Grouped items={filt(d.tasks)} onOpen={(t) => nav('/team-tasks/' + t.id)} who={!user} /></div>}
        {view === 'jobs' && <div className="card"><div className="tbl-wrap"><table className="t"><thead><tr><th>Job</th><th>PO</th><th>Client</th><th>Vendor</th><th>Inspector(s)</th><th>Date</th><th className="num">SKUs done</th><th>Status</th></tr></thead><tbody>
          {d.jobs.map((j) => <tr key={j.id} className="rowlink" onClick={() => nav('/request/' + j.id)}><td><b>{j.job_no || j.req_no}</b></td><td>{j.po_no}</td><td>{j.client_code}</td><td>{j.vendor_name}</td><td>{[j.inspector, j.inspector2].filter(Boolean).join(' + ') || '—'}</td><td>{fdate(j.scheduled_date)}</td><td className="num">{j.done}/{j.skus}</td><td><span className="badge">{j.status}</span></td></tr>)}
          {!d.jobs.length && <tr><td colSpan="8"><Empty>No open jobs.</Empty></td></tr>}</tbody></table></div></div>}
        {view === 'log' && <TimeLog log={d.log} />}
      </> : !d.items ? <Spinner /> : <div className="card"><Grouped items={filt(d.items)} onOpen={(t) => nav('/team-tasks/' + t.id)} who /></div>}</Loader>
      <Modal open={!!id} wide title="Task" onClose={() => nav('/team-tasks')}>{id && <TaskView id={id} meta={M} onChanged={changed} onEdit={(t) => setForm(t)} />}</Modal>
      <Modal open={!!form} wide title={form?.id ? 'Edit task' : 'Assign task'} onClose={() => setForm(null)}>{form && <TaskForm meta={M} init={form} onClose={() => setForm(null)} onSaved={() => { setForm(null); changed(); }} />}</Modal>
    </>}</Loader>
  </Page>;
}

/** Day-wise: check-in / check-out sessions next to task status changes — hours and work in one place. */
export function TimeLog({ log }) {
  if (!log.length) return <div className="card"><Empty>No check-ins or task activity in this period.</Empty></div>;
  return log.map((d) => <div key={d.date} className="card tl-day"><div className="card-h"><h2 style={{ margin: 0 }}>{new Date(d.date + 'T00:00').toLocaleDateString('en-IN', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' })}</h2><span className="muted">{d.net ? hm(d.net) + ' on duty' : 'no check-in'} · {d.activity.length} task updates</span></div>
    <div className="tl">{[...d.sessions.map((s) => ({ at: s.at, k: 's', s })), ...d.activity.map((a) => ({ at: a.created_at, k: 'a', a }))].sort((a, b) => a.at.localeCompare(b.at)).map((x, i) => x.k === 's'
      ? <div key={i} className="tl-i s"><b>{tm(x.s.at)}–{x.s.out_at ? tm(x.s.out_at) : 'now'}</b> 📍 {x.s.uname ? x.s.uname + ' at ' : ''}{x.s.vname || 'site'}{x.s.purpose ? ' · ' + x.s.purpose : ''}</div>
      : <div key={i} className="tl-i a"><b>{tm(x.a.created_at)}</b> ✓ {x.a.task_no} · {x.a.title} — {x.a.text} <small>({x.a.name})</small></div>)}</div></div>);
}

/* ---------- inspector app ---------- */
export function AppTasks() {
  const nav = useNavigate(); const meta = useApi('tasks/meta'); const q = useApi('tasks', { scope: 'mine' }); const [b, setB] = useState(''); const [form, setForm] = useState(false); const { refresh } = useAuth();
  return <MPage title="My Tasks" right={<button className="mbtn-s" onClick={() => setForm(true)}>+ Task</button>}>
    <Loader q={q}>{(d) => <>
      <div className="tcnt mob">{BUCKETS.map(([k, l]) => <a key={k} href="#" className={'c-' + k + (b === k ? ' on' : '')} onClick={(e) => { e.preventDefault(); setB(b === k ? '' : k); }}><b>{d.counts[k]}</b>{l}</a>)}</div>
      <div className="mcard" style={{ padding: '4px 10px' }}><Grouped items={d.items} only={b} onOpen={(t) => nav('/app/tasks/' + t.id)} /></div></>}</Loader>
    {form && meta.data && <div className="msheet"><div className="msheet-b"><div className="dh"><b>New task (for me)</b><button className="btn sm" onClick={() => setForm(false)}>✕</button></div>
      <TaskForm mobile meta={meta.data} init={{}} onClose={() => setForm(false)} onSaved={(id) => { setForm(false); refresh(); nav('/app/tasks/' + id); }} /></div></div>}
  </MPage>;
}
export function AppTask() {
  const { id } = useParams(); const meta = useApi('tasks/meta'); const { refresh } = useAuth();
  return <MPage title="Task" back="/app/tasks">{meta.data ? <div className="mcard"><TaskView mobile id={id} meta={meta.data} onChanged={refresh} /></div> : <Spinner />}</MPage>;
}

/** Inside a QC job: linked tasks + the job's comment thread. */
export function JobWork({ job, mobile }) {
  const nav = useNavigate(); const q = useApi('tasks', { scope: 'all', job: job.id, done: 1 }); const meta = useApi('tasks/meta'); const [form, setForm] = useState(false); const [open, setOpen] = useState(!mobile);
  const body = <>
    <div className="card-h" style={{ marginBottom: 6 }}><b>Tasks on this job</b>{meta.data && <button className="btn sm" onClick={() => setForm(true)}>+ Add task</button>}</div>
    {q.data && (q.data.items.length ? q.data.items.map((t) => <TaskRow key={t.id} t={t} who onOpen={() => nav((mobile ? '/app/tasks/' : '/tasks/') + t.id)} />) : <p className="muted" style={{ fontSize: 12.5, margin: '0 0 8px' }}>No tasks yet — add a follow-up, CAPA or manual check.</p>)}
    <b style={{ display: 'block', margin: '12px 0 6px' }}>💬 Job discussion</b><JobThread jobId={job.id} />
    {form && meta.data && (mobile ? <div className="msheet"><div className="msheet-b"><div className="dh"><b>New task · {job.job_no || job.req_no}</b><button className="btn sm" onClick={() => setForm(false)}>✕</button></div>
      <TaskForm mobile meta={meta.data} init={{ type: 'QC_FOLLOWUP', job_id: job.id, client_id: job.client_id, vendor_id: job.vendor_id, po_no: job.po_no }} onClose={() => setForm(false)} onSaved={() => { setForm(false); q.reload(); }} /></div></div>
      : <Modal open wide title={'New task · ' + (job.job_no || job.req_no)} onClose={() => setForm(false)}><TaskForm meta={meta.data} init={{ type: 'QC_FOLLOWUP', job_id: job.id, client_id: job.client_id, vendor_id: job.vendor_id, po_no: job.po_no }} onClose={() => setForm(false)} onSaved={() => { setForm(false); q.reload(); }} /></Modal>)}
  </>;
  if (mobile) return <div className="mcard"><a href="#" className="card-h" style={{ margin: 0, color: 'inherit' }} onClick={(e) => { e.preventDefault(); setOpen(!open); }}><b>📝 Tasks & discussion</b><span>{open ? '▲' : '▼'}</span></a>{open && <div style={{ marginTop: 10 }}>{body}</div>}</div>;
  return <div className="card"><h2 className="mb">Tasks & discussion</h2>{body}</div>;
}
