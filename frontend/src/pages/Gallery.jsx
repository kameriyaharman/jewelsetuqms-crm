import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Page } from '../app/Layout';
import { fileUrl, get, post } from '../app/api';
import { useAuth } from '../app/auth';
import { Empty, Modal, Sel, Spinner, useToast } from '../app/ui';
import { fdate, fdt } from '../app/util';

const SEV = { CRITICAL: ['Critical', 'b-fail'], MAJOR: ['Major', 'b-pending'], MINOR: ['Minor', 'b-draft'] };
const VIS_IC = { ALL: '👥', CLIENT: '🏢', VENDOR: '🏭', INTERNAL: '🔒' };

/** Issues / Defect gallery — same page for Admin (all), Client (own, approved, made visible) and Vendor (own, approved, made visible). */
export default function Gallery() {
  const { me } = useAuth(); const toast = useToast(); const role = me?.user?.role;
  const [f, setF] = useState({ client: '', vendor: '', insp: '', sev: '', cat: '', vis: '', q: '', from: '', to: '', pinned: '' });
  const [d, setD] = useState(null); const [rows, setRows] = useState([]); const [page, setPage] = useState(1); const [busy, setBusy] = useState(false);
  const [sel, setSel] = useState([]); const [view, setView] = useState(null); const [clean, setClean] = useState(false);
  const load = async (pg = 1) => {
    setBusy(true);
    try { const r = await get('gallery', { ...Object.fromEntries(Object.entries(f).filter(([, v]) => v)), page: pg });
      setRows((x) => (pg === 1 ? r.rows : [...x, ...r.rows])); setPage(pg); setD((o) => (pg === 1 ? r : { ...o, ...r, categories: o?.categories, clients: o?.clients, vendors: o?.vendors, inspectors: o?.inspectors })); }
    catch (e) { toast(e.message, 'err'); }
    setBusy(false);
  };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => { const t = setTimeout(() => { setSel([]); load(1); }, 250); return () => clearTimeout(t); }, [JSON.stringify(f)]);
  const set = (k) => (v) => setF((x) => ({ ...x, [k]: v?.target ? v.target.value : v }));
  const apply = async (ch, ids = sel) => { try { const r = await post('gallery/set', { ids, ...ch }); toast(r.message); setRows((x) => x.map((p) => (ids.includes(p.id) ? { ...p, ...ch, pinned: ch.pinned !== undefined ? (ch.pinned ? 1 : 0) : p.pinned } : p))); if (view && ids.includes(view.id)) setView((v) => ({ ...v, ...ch })); } catch (e) { toast(e.message, 'err'); } };
  const M = d?.manage; const toggle = (id) => setSel((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
  return <Page title="Issues Gallery" sub={role === 'client' ? 'Defect photos from your approved QC reports' : role === 'vendor' ? 'Defect photos from approved QC reports of your factory — use them to fix the root cause' : `Defect & issue photos uploaded by QC inspectors — last ${d?.days || 30} days + pinned`}
    actions={M && <button className="btn" onClick={() => setClean(true)}>🗂 30-day review</button>}>
    <div className="card"><div className="filters" style={{ margin: 0 }}>
      {d?.clients?.length > 0 && <div><label>Client</label><Sel value={f.client} onChange={set('client')} options={d.clients.map((c) => [c.id, c.code])} blank="All" /></div>}
      {d?.vendors?.length > 0 && <div><label>Vendor</label><Sel value={f.vendor} onChange={set('vendor')} options={d.vendors.map((c) => [c.id, c.name])} blank="All" /></div>}
      {d?.inspectors?.length > 0 && <div><label>Inspector</label><Sel value={f.insp} onChange={set('insp')} options={d.inspectors.map((c) => [c.id, c.name])} blank="All" /></div>}
      <div><label>Severity</label><Sel value={f.sev} onChange={set('sev')} options={Object.entries(SEV).map(([k, [l]]) => [k, l])} blank="All" /></div>
      {d?.categories?.length > 0 && <div><label>Issue category</label><Sel value={f.cat} onChange={set('cat')} options={d.categories} blank="All" /></div>}
      {M && <div><label>Visible to</label><Sel value={f.vis} onChange={set('vis')} options={Object.entries(d.vis)} blank="Any" /></div>}
      <div><label>From</label><input type="date" value={f.from} onChange={set('from')} /></div><div><label>To</label><input type="date" value={f.to} onChange={set('to')} /></div>
      <div><label>PO / SKU</label><input type="text" value={f.q} onChange={set('q')} placeholder="Search" /></div>
      {M && <label className="gl-chk"><input type="checkbox" checked={!!f.pinned} onChange={(e) => set('pinned')(e.target.checked ? '1' : '')} /> 📌 Pinned only</label>}</div></div>
    {M && sel.length > 0 && <div className="card gl-bulk"><b>{sel.length} selected</b>
      <span>Visible to:</span>{Object.entries(d.vis).map(([k, l]) => <button key={k} className="btn sm" onClick={() => apply({ visibility: k })}>{VIS_IC[k]} {l}</button>)}
      <button className="btn sm gold" onClick={() => apply({ pinned: 1 })}>📌 Keep (pin)</button><button className="btn sm" onClick={() => apply({ pinned: 0 })}>Unpin</button>
      <button className="btn sm ghost" onClick={() => setSel([])}>Clear</button></div>}
    {!d ? <Spinner /> : !rows.length ? <div className="card"><Empty>{busy ? 'Loading…' : 'No issue photos for these filters.'}</Empty></div> : <>
      <p className="muted" style={{ fontSize: 12.5, margin: '0 2px 8px' }}>{d.total} photo{d.total === 1 ? '' : 's'}{M ? ' · tick photos to change visibility or pin them together' : ''}</p>
      <div className="gl-grid">{rows.map((p) => <div key={p.id} className={'gl-card' + (sel.includes(p.id) ? ' on' : '')}>
        <button type="button" className="gl-img" onClick={() => setView(p)}><img loading="lazy" src={fileUrl(p.path)} alt={p.sku} />
          {p.severity && <span className={'badge gl-sev ' + (SEV[p.severity] || SEV.MAJOR)[1]}>{(SEV[p.severity] || SEV.MAJOR)[0]}</span>}
          {M && <span className="gl-flags">{+p.pinned ? '📌' : ''}<i title={d.vis[p.visibility || 'ALL']}>{VIS_IC[p.visibility || 'ALL']}</i></span>}</button>
        {M && <input type="checkbox" className="gl-sel" checked={sel.includes(p.id)} onChange={() => toggle(p.id)} />}
        <div className="gl-meta"><b>{p.category || 'Defect'}{p.defect_type ? ' · ' + p.defect_type : ''}</b>
          <small>{role !== 'client' ? p.client_code + ' · ' : ''}{role !== 'vendor' ? p.vendor_name + ' · ' : ''}PO {p.po_no}</small>
          <small><span className="mono">{p.sku}</span> · {fdate(p.created_at, 'd M')}{p.inspector ? ' · ' + p.inspector.split(' ')[0] : ''}</small></div></div>)}</div>
      {rows.length < d.total && <div style={{ textAlign: 'center', margin: 14 }}><button className="btn" disabled={busy} onClick={() => load(page + 1)}>{busy ? 'Loading…' : `Load more (${d.total - rows.length} left)`}</button></div>}</>}
    <Modal open={!!view} wide title={view ? `${view.sku} · PO ${view.po_no}` : ''} onClose={() => setView(null)}>{view && <div className="gl-view">
      <img src={fileUrl(view.path)} alt={view.sku} />
      <div className="gl-side">
        <div className="kv">{[['Issue category', view.category || '—'], ['Defect', view.defect_type || '—'], ['Severity', view.severity ? SEV[view.severity][0] : '—'], ['Client', view.client_code + ' · ' + view.client_name], ['Vendor', view.vendor_name],
          ['PO / SKU', `${view.po_no} / ${view.sku}`], ['Job', view.job_no], ['Rej / inspected', `${view.rejected_qty} / ${view.inspected_qty}`], ['Date', fdt(view.created_at)], ['Inspector', view.inspector ? `${view.inspector}${view.insp_code ? ' (' + view.insp_code + ')' : ''}` : '—'], ['Report', view.report_no || 'In QC']].map(([k, v]) => <div key={k}><small>{k}</small><b>{v}</b></div>)}</div>
        {view.remark && <p className="note">{view.remark}</p>}
        {M && <>
          <div className="f"><label>Who can see this photo</label><div className="seg wrap">{Object.entries(d.vis).map(([k, l]) => <button type="button" key={k} className={(view.visibility || 'ALL') === k ? 'on' : ''} onClick={() => apply({ visibility: k }, [view.id])}>{VIS_IC[k]} {l}</button>)}</div>
            <small className="muted">Clients / vendors only ever see photos of approved reports.</small></div>
          <div className="f"><label>Severity tag</label><div className="seg">{Object.entries(SEV).map(([k, [l]]) => <button type="button" key={k} className={view.severity === k ? 'on' : ''} onClick={() => apply({ severity: k }, [view.id])}>{l}</button>)}</div></div>
          <button className={'btn ' + (+view.pinned ? '' : 'gold')} onClick={() => apply({ pinned: +view.pinned ? 0 : 1 }, [view.id])}>{+view.pinned ? 'Unpin (allow 30-day cleanup)' : '📌 Keep — do not auto-clean'}</button></>}
        {role !== 'client' && role !== 'vendor' && <Link className="btn ghost" to={'/request/' + view.job_id}>Open job ›</Link>}
      </div></div>}</Modal>
    {clean && <Cleanup onClose={() => setClean(false)} onDone={() => { setClean(false); load(1); }} />}
  </Page>;
}

/** One batch summary for everything older than 30 days and not pinned — no popup per image. */
function Cleanup({ onClose, onDone }) {
  const [s, setS] = useState(null); const [word, setWord] = useState(''); const [busy, setBusy] = useState(false); const toast = useToast();
  useEffect(() => { get('gallery/cleanup').then(setS).catch((e) => toast(e.message, 'err')); }, [toast]);
  const go = async () => { setBusy(true); try { const r = await post('gallery/cleanup', { confirm: word }); toast(r.message); onDone(); } catch (e) { toast(e.message, 'err'); } setBusy(false); };
  return <Modal open title={`30-day review — un-pinned photos older than ${s?.days || 30} days`} onClose={onClose}>{!s ? <Spinner /> : !s.count ? <p>Nothing to review — every photo is newer than {s.days} days or pinned. ✓</p> : <>
    <div className="kv"><div><small>Photos</small><b>{s.count}</b></div><div><small>Space</small><b>{s.mb} MB</b></div><div><small>Oldest</small><b>{fdate(s.oldest)}</b></div><div><small>Report locked & saved</small><b>{s.approved}</b></div></div>
    <p className="muted" style={{ fontSize: 12.5 }}>Pin anything you want to keep from the gallery first (📌). On clean-up, photos of designs whose locked PDF report is saved are deleted — the report keeps them. Photos without a saved locked report ({s.open}) are only hidden from the gallery, never deleted.</p>
    <div className="gl-mini">{s.sample.map((p) => <img key={p.id} loading="lazy" src={fileUrl(p.path)} alt="" />)}</div>
    <div className="gl-by">{s.by.map((x) => <div key={x.k}><span>{x.k}</span><b>{x.n}</b></div>)}</div>
    {s.can_delete ? <><div className="f" style={{ marginTop: 10 }}><label>Type CLEAN to confirm</label><input type="text" value={word} onChange={(e) => setWord(e.target.value)} /></div>
      <div className="row-end"><button className="btn" onClick={onClose}>Not now</button><button className="btn" style={{ background: 'var(--ruby)', color: '#fff', borderColor: 'var(--ruby)' }} disabled={busy || word.trim().toUpperCase() !== 'CLEAN'} onClick={go}>{busy ? 'Cleaning…' : `Clean ${s.count} photos`}</button></div></>
      : <p className="note">Only Super Admin can run the clean-up. You can pin photos to keep them.</p>}</>}</Modal>;
}
