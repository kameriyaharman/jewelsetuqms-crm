import { useEffect, useState } from 'react';
import { FileDown, FileText, Plus, Search, Trash2, X } from 'lucide-react';
import { apiUrl, get, post, upload } from '../api';
import { fmtDate } from '../site';
import { useAdmin } from './Admin';
import { usePaged, Pager } from './pager';

const CATS = ['Quality Manuals', 'AQL & Standards', 'QC Checklists', 'Sample Reports'];
const fsize = (b) => (!b ? '' : b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');

/** PDF library — every file shown on /resources (and offered inside articles). */
export function Magnets() {
  const { toast, me } = useAdmin();
  const [rows, setRows] = useState(null); const [edit, setEdit] = useState(null); const [file, setFile] = useState(null); const [busy, setBusy] = useState(false);
  const load = () => get('site/admin/magnets').then((r) => setRows(r.rows)).catch(() => setRows([]));
  useEffect(() => { load(); }, []);
  const save = async (e) => {
    e.preventDefault(); setBusy(true);
    const fd = new FormData();
    ['id', 'title', 'description', 'category', 'meta', 'sort'].forEach((k) => fd.append(k, edit[k] ?? ''));
    if (Number(edit.active)) fd.append('active', '1'); if (Number(edit.gated)) fd.append('gated', '1'); if (edit.remove_file) fd.append('remove_file', '1');
    if (file) fd.append('file', file);
    try { const r = await upload('site/admin/magnet/save', fd); toast(r.message); setEdit(null); setFile(null); load(); } catch (x) { toast(x.message, 1); } finally { setBusy(false); }
  };
  const del = async (m) => { if (!confirm('Delete “' + m.title + '”? It disappears from the Resources page and from any article.')) return; await post('site/admin/magnet/delete', { id: m.id }); toast('Deleted.'); load(); };
  return <>
    <div className="atop"><div><h1 className="serif">PDF library</h1><p>Quality manuals, AQL charts, checklists and sample reports shown on the <a href={(import.meta.env.BASE_URL || '/') + 'resources'} target="_blank" rel="noopener" style={{ color: 'var(--gold-d)' }}>Resources page</a>. Visitors see the title, category, pages and file size before they download.</p></div>
      <div className="acts"><button className="btn btn-gold btn-sm" onClick={() => { setFile(null); setEdit({ title: '', description: '', category: CATS[0], meta: '', sort: 0, active: 1, gated: 0 }); }}><Plus />Add a PDF</button></div></div>
    {rows && rows.some((m) => !m.file_path && !Number(m.sample)) && <div className="notice">Some documents have no file yet — the website shows them as “Coming soon” with a “Request a copy” button. Upload the PDF to make them downloadable.</div>}
    <div className="pgrid">{(rows || []).map((m) => <div key={m.id} className="card mg">
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 10 }}><div><small style={{ color: 'var(--gold-d)', fontWeight: 700, fontSize: 11, letterSpacing: '.08em', textTransform: 'uppercase' }}>{m.category || 'Uncategorised'}</small><h3>{m.title}</h3></div>
        <span className={'st ' + (Number(m.active) ? 'st-WON' : 'st-LOST')}>{Number(m.active) ? 'On website' : 'Hidden'}</span></div>
      <p>{m.description}</p>
      <div className="row"><span>{Number(m.gated) ? '🔒 Name + email before download' : 'Direct download'}</span><span><b>{m.downloads}</b> leads</span></div>
      <div className="row">{m.file_url ? <a href={m.file_url} target="_blank" rel="noopener" style={{ color: 'var(--gold-d)', display: 'inline-flex', gap: 6, alignItems: 'center' }}><FileText size={15} />{m.file_name}{m.file_size ? ` · ${fsize(m.file_size)}` : ''}{m.pages ? ` · ${m.pages} p` : ''}</a>
        : Number(m.sample) ? <span style={{ color: 'var(--ok, #1d7a4c)' }}>Built automatically from “Sample QC certificate” content</span> : <span style={{ color: '#b42318' }}>No file uploaded yet</span>}</div>
      <div className="acts"><button className="btn btn-line btn-sm" onClick={() => { setFile(null); setEdit({ ...m }); }}>Edit</button>
        {me.user.role === 'super_admin' && !Number(m.sample) && <button className="btn btn-sm" style={{ color: '#b42318' }} onClick={() => del(m)}><Trash2 /></button>}</div>
    </div>)}</div>
    {edit && <><div className="drawer-ovl" onClick={() => setEdit(null)} />
      <form className="drawer" onSubmit={save}>
        <div className="dh"><h3>{edit.id ? 'Edit PDF' : 'Add a PDF'}</h3><button type="button" onClick={() => setEdit(null)}><X /></button></div>
        <div className="db">
          <label className="fl">Title (as shown on the website)</label><input className="inp" value={edit.title} onChange={(e) => setEdit({ ...edit, title: e.target.value })} required />
          <label className="fl">Category (tab on the Resources page)</label>
          <input className="inp" list="pdfcats" value={edit.category || ''} onChange={(e) => setEdit({ ...edit, category: e.target.value })} /><datalist id="pdfcats">{CATS.map((c) => <option key={c} value={c} />)}</datalist>
          <label className="fl">What is inside — one line</label><input className="inp" placeholder="e.g. Rev 2.0 · stage-gate checklist · Hindi + English" value={edit.meta || ''} onChange={(e) => setEdit({ ...edit, meta: e.target.value })} />
          <label className="fl">Short description</label><textarea className="inp" rows={3} value={edit.description || ''} onChange={(e) => setEdit({ ...edit, description: e.target.value })} />
          <label className="fl">File (PDF){edit.file_name ? ' — current: ' + edit.file_name : ''}</label>
          <input type="file" accept=".pdf,.xlsx,.docx,.zip" onChange={(e) => setFile(e.target.files[0])} />
          {edit.file_name && !file && <label className="tgl" style={{ marginTop: 8 }}>Remove the current file<button type="button" className={'sw' + (edit.remove_file ? ' on' : '')} onClick={() => setEdit({ ...edit, remove_file: !edit.remove_file })} /></label>}
          <div className="tgl">Ask for name + work email before download (lead capture)<button type="button" className={'sw' + (Number(edit.gated) ? ' on' : '')} onClick={() => setEdit({ ...edit, gated: Number(edit.gated) ? 0 : 1 })} /></div>
          <div className="tgl">Show on website<button type="button" className={'sw' + (Number(edit.active) ? ' on' : '')} onClick={() => setEdit({ ...edit, active: Number(edit.active) ? 0 : 1 })} /></div>
          <label className="fl">Order (smaller first)</label><input className="inp" type="number" value={edit.sort ?? 0} onChange={(e) => setEdit({ ...edit, sort: e.target.value })} style={{ maxWidth: 120 }} />
        </div>
        <div className="df"><span /><button className="btn btn-navy btn-sm" disabled={busy}>{busy ? 'Saving…' : 'Save'}</button></div>
      </form></>}
  </>;
}

export function Downloads() {
  const [rows, setRows] = useState(null); const [q, setQ] = useState('');
  useEffect(() => { get('site/admin/downloads').then((r) => setRows(r.rows)).catch(() => setRows([])); }, []);
  const list = (rows || []).filter((r) => !q || [r.name, r.company, r.email].join(' ').toLowerCase().includes(q.toLowerCase()));
  const pg = usePaged(list, 25, q);
  return <>
    <div className="atop"><div><h1 className="serif">PDF download leads</h1><p>People who left their name and email to download a PDF — warm leads for follow-up.</p></div>
      <div className="acts"><label className="sbox"><Search /><input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search…" /></label>
        <a className="btn btn-navy btn-sm" href={apiUrl('site/admin/downloads.csv')}><FileDown />Export CSV</a></div></div>
    <div className="card"><div className="tbl-wrap"><table className="tbl">
      <thead><tr><th>Name</th><th>Email</th><th>Lead magnet</th><th>From article</th><th>Date</th></tr></thead>
      <tbody>{!rows ? <tr><td colSpan={5}>Loading…</td></tr> : !list.length ? <tr><td colSpan={5} style={{ textAlign: 'center', padding: 30, color: 'var(--muted)' }}>No downloads yet.</td></tr>
        : pg.rows.map((r) => <tr key={r.id} style={{ cursor: 'default' }}><td><b>{r.name}</b><small>{r.company}</small></td><td><a href={'mailto:' + r.email} style={{ color: 'var(--gold-d)' }}>{r.email}</a></td>
          <td>{r.magnet || '—'}</td><td style={{ maxWidth: 260 }}>{r.post || '—'}</td><td style={{ color: 'var(--muted)', whiteSpace: 'nowrap' }}>{fmtDate(r.created_at)}</td></tr>)}</tbody>
    </table></div><Pager pg={pg} label="downloads" /></div>
  </>;
}
