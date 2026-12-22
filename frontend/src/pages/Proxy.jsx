import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Page } from '../app/Layout';
import { apiUrl, post, upload } from '../app/api';
import { Empty, Modal, Sel, useApi, useToast } from '../app/ui';
import { fdate, num, today } from '../app/util';
import { packFile } from './Tasks';

/** reason / source tag + inspector + date — shared by every back-office entry form */
function Who({ meta, f, set, dateLabel = 'QC date', optional = false }) {
  return <div className="tf2">
    <div className="f"><label>Inspector (entry is recorded in this name){optional ? ' — optional' : ' *'}</label><Sel value={f.inspector_id || ''} onChange={(v) => set('inspector_id', v)} options={meta.inspectors.map((i) => [i.id, `${i.emp_code} · ${i.name}`])} blank="Select inspector" /></div>
    <div className="f"><label>{dateLabel} *</label><input type="date" max={today()} value={f.date || ''} onChange={(e) => set('date', e.target.value)} /></div>
    <div className="f wide"><label>Reason / source *</label><div className="seg wrap">{meta.tags.map((t) => <button type="button" key={t} className={f.tag === t ? 'on' : ''} onClick={() => set('tag', t)}>{t}</button>)}</div></div>
  </div>;
}

/** Admin / Back Office: QC entry for one design on behalf of an inspector (date, qty, photos, reason). */
export function ProxyEntry({ item, onClose, onDone }) {
  const meta = useApi('proxy/meta'); const toast = useToast(); const [busy, setBusy] = useState(false);
  const pend = item.line ? item.line.pending : +item.ready_qty;
  const [f, setF] = useState({ inspector_id: item.inspector_id || '', date: today(), tag: '', checked: pend || '', ok: pend || '', rej: 0, note: '', photos: [] });
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }));
  const save = async () => {
    if (!f.inspector_id || !f.tag) { toast('Choose the inspector and the reason / source', 'err'); return; }
    setBusy(true); const fd = new FormData(); ['inspector_id', 'date', 'tag', 'checked', 'ok', 'rej', 'note'].forEach((k) => fd.append(k, f[k])); fd.append('item_id', item.id);
    for (const p of f.photos) fd.append('photos[]', await packFile(p));
    try { const r = await upload('proxy/entry', fd); toast(r.message); onDone(); } catch (e) { toast(e.message, 'err'); } setBusy(false);
  };
  return <Modal open wide title={`Back-office QC entry · ${item.sku}`} onClose={onClose}>{!meta.data ? null : <>
    <p className="muted" style={{ marginTop: 0, fontSize: 12.5 }}>Use when the inspector could not enter it in the app. Reports show the inspector; the log shows <b>Entered by you (proxy)</b>. The entry goes to Pending Review like a normal one. Pending on this design: <b>{num(pend)}</b> pcs.</p>
    <Who meta={meta.data} f={f} set={set} />
    <div className="tf2"><div className="f"><label>Checked qty *</label><input type="number" min="1" value={f.checked} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, checked: v, ok: Math.max(0, (+v || 0) - (+x.rej || 0)) })); }} /></div>
      <div className="f"><label>OK qty</label><input type="number" min="0" value={f.ok} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, ok: v, rej: Math.max(0, (+x.checked || 0) - (+v || 0)) })); }} /></div>
      <div className="f"><label>Repair / reject qty</label><input type="number" min="0" value={f.rej} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, rej: v, ok: Math.max(0, (+x.checked || 0) - (+v || 0)) })); }} /></div></div>
    {+f.checked > 0 && +f.checked < pend && <div className="xshort">Short entry: {num(f.checked)} of {num(pend)} — balance {num(pend - f.checked)} pcs stays pending as the next lot.</div>}
    <div className="f"><label>Remark</label><input type="text" value={f.note} onChange={(e) => set('note', e.target.value)} placeholder="e.g. Inspector phone had no network at Sitapura" /></div>
    <div className="f"><label>Photos (optional)</label><input type="file" multiple accept="image/*" onChange={(e) => set('photos', [...e.target.files])} /></div>
    <div className="row-end"><button className="btn" onClick={onClose}>Cancel</button><button className="btn gold" disabled={busy} onClick={save}>{busy ? 'Saving…' : 'Save QC entry'}</button></div></>}</Modal>;
}

/** + / − pieces on a design with a reason (PO / job card qty vs checked mismatch). */
export function QtyAdjust({ item, onClose, onDone }) {
  const toast = useToast(); const [f, setF] = useState({ qty: '', reason: '' }); const [busy, setBusy] = useState(false);
  const go = async () => { setBusy(true); try { const r = await post('proxy/adjust', { item_id: item.id, ...f }); toast(r.message); onDone(); } catch (e) { toast(e.message, 'err'); } setBusy(false); };
  return <Modal open title={`Qty adjustment · ${item.sku}`} onClose={onClose}>
    {item.line && <div className="kv"><div><small>Order</small><b>{num(item.line.order)}</b></div><div><small>Accepted</small><b>{num(item.line.accepted)}</b></div><div><small>Pending</small><b>{num(item.line.pending)}</b></div></div>}
    <div className="f mt"><label>Adjust accepted qty by (+ adds, − removes) *</label><input type="number" value={f.qty} onChange={(e) => setF({ ...f, qty: e.target.value })} placeholder="e.g. 12 or -5" /></div>
    <div className="f"><label>Reason *</label><textarea rows={2} value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} placeholder="e.g. 12 pcs counted OK at dispatch, missed in lot 2 entry" /></div>
    <p className="muted" style={{ fontSize: 12 }}>Shown in the lot-wise log and the audit trail with your name. The job card still closes only when the order qty is reached or an Admin / Back Office closes it.</p>
    <div className="row-end"><button className="btn" onClick={onClose}>Cancel</button><button className="btn gold" disabled={busy || !+f.qty || f.reason.trim().length < 5} onClick={go}>Save adjustment</button></div></Modal>;
}

/** QC Jobs list: mark the selected jobs' open lots as QC done (full presented qty OK). */
export function BulkDone({ ids, onClose, onDone }) {
  const meta = useApi('proxy/meta'); const lots = useApi('proxy/lots', { ids: ids.join(',') }); const [qty, setQty] = useState({});
  const qv = (l) => qty[l.id] || { c: l.ready_qty, ok: l.ready_qty, rej: 0 };
  const setQ = (l, k, v) => setQty((x) => { const o = { ...qv(l), [k]: v === '' ? '' : Math.max(0, +v) }; if (k === 'c') { o.ok = Math.max(0, (+o.c || 0) - (+o.rej || 0)); } if (k === 'ok') o.rej = Math.max(0, (+o.c || 0) - (+o.ok || 0)); if (k === 'rej') o.ok = Math.max(0, (+o.c || 0) - (+o.rej || 0)); return { ...x, [l.id]: o }; }); const toast = useToast(); const [f, setF] = useState({ inspector_id: '', date: today(), tag: '', note: '' }); const [res, setRes] = useState(null); const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((x) => ({ ...x, [k]: v }));
  const go = async () => { if (!f.tag) { toast('Choose the reason / source', 'err'); return; } setBusy(true); try { const q2 = {}; (lots.data ? lots.data.rows : []).forEach((l) => { q2[l.id] = qv(l); }); const r = await post('proxy/bulk-done', { ids, ...f, qty: q2 }); setRes(r); toast(r.message); } catch (e) { toast(e.message, 'err'); } setBusy(false); };
  return <Modal open wide title={`Mark QC done · ${ids.length} job(s)`} onClose={() => (res ? onDone() : onClose())}>{!meta.data ? null : res ? <>
    <p>{res.message}</p>{res.skipped.length > 0 && <div className="note rose">{res.skipped.map((s, i) => <div key={i}>{s.ref} — {s.why}</div>)}</div>}
    <div className="row-end"><button className="btn pri" onClick={onDone}>Close</button></div></> : <>
    <p className="muted" style={{ marginTop: 0, fontSize: 12.5 }}>Fill <b>Checked / OK / Repair</b> for each design below (pre-filled with the full presented qty as OK). Checked 0 = skip that design. Fewer than presented → the balance stays pending as the next lot. Entries go to Pending Review in the inspector's name. For many dates use <Link to="/proxy-excel">Bulk QC done from Excel</Link>.</p>
    {lots.data && (lots.data.rows.length ? <div className="tbl-wrap" style={{ maxHeight: 300, overflow: 'auto', marginBottom: 10 }}><table className="t"><thead><tr><th>Job / PO</th><th>Design</th><th className="num">Order</th><th className="num">Pending</th><th className="num">Presented</th><th>Checked</th><th>OK</th><th>Repair</th></tr></thead><tbody>
      {lots.data.rows.map((l) => { const v = qv(l); const inp = (k) => <input type="number" min="0" value={v[k]} onChange={(e) => setQ(l, k, e.target.value)} style={{ width: 72, padding: '4px 6px' }} />;
        return <tr key={l.id}><td><small>{l.job_no}<br />{l.po_no}</small></td><td className="mono"><b>{l.sku}</b>{l.lot_seq > 1 && <small> · lot {l.lot_seq}</small>}</td><td className="num">{num(l.order)}</td><td className="num">{num(l.pending)}</td><td className="num">{num(l.ready_qty)}</td><td>{inp('c')}</td><td>{inp('ok')}</td><td>{inp('rej')}</td></tr>; })}</tbody></table></div>
      : <div className="note">No open lot in the selected job(s).</div>)}
    <Who meta={meta.data} f={f} set={set} optional />
    <small className="muted">Inspector empty = each job's assigned inspector.</small>
    <div className="f mt"><label>Remark</label><input type="text" value={f.note} onChange={(e) => set('note', e.target.value)} /></div>
    <div className="row-end"><button className="btn" onClick={onClose}>Cancel</button><button className="btn gold" disabled={busy} onClick={go}>{busy ? 'Saving…' : `Mark QC done (${ids.length})`}</button></div></>}</Modal>;
}

/** Excel: PO + design + QC date + inspector + checked / OK / repair → date-wise QC entries. */
export default function ProxyExcel() {
  const meta = useApi('proxy/meta'); const toast = useToast(); const [file, setFile] = useState(null); const [d, setD] = useState(null); const [tag, setTag] = useState(''); const [busy, setBusy] = useState(false); const [res, setRes] = useState(null);
  const up = async (e) => { e.preventDefault(); if (!file) return; setBusy(true); setRes(null); const fd = new FormData(); fd.append('file', file); try { setD(await upload('proxy/excel', fd)); } catch (x) { toast(x.message, 'err'); } setBusy(false); };
  const commit = async () => { setBusy(true); try { const r = await post('proxy/excel/commit', { tag }); setRes(r); setD(null); toast(r.message); } catch (x) { toast(x.message, 'err'); } setBusy(false); };
  const good = d ? d.rows.filter((r) => !r.error).length : 0;
  return <Page title="Bulk QC Done (Excel)" sub="Admin & Back Office — design / PO wise, date-wise checked, OK and repair qty saved in the inspector's name" actions={<a className="btn" href={apiUrl('proxy/template')}>⬇ Excel template</a>}>
    <div className="card"><form onSubmit={up} className="filters" style={{ margin: 0, alignItems: 'flex-end' }}>
      <div className="f" style={{ margin: 0 }}><label>Excel file (PO No, SKU / Design No, QC Date, Inspector, Checked, OK, Repair / Reject, Remark)</label><input type="file" accept=".xlsx,.csv" onChange={(e) => setFile(e.target.files[0] || null)} /></div>
      <button className="btn pri" disabled={!file || busy}>{busy && !d ? 'Reading…' : 'Upload & check'}</button></form>
      <p className="muted" style={{ fontSize: 12, marginBottom: 0 }}>Several dates for one design are saved as separate lots, oldest first. Fewer pieces than pending → balance stays pending. Job cards close only when the full qty is accepted or an Admin / Back Office closes them.</p></div>
    {res && <div className="card"><p style={{ margin: 0 }}>{res.message}</p>{res.skipped.length > 0 && <div className="note rose mt">{res.skipped.map((s, i) => <div key={i}>{s}</div>)}</div>}</div>}
    {d && <div className="card"><h2 className="mb">{d.file} — {good} ready, {d.rows.length - good} with errors</h2>
      <div className="tbl-wrap"><table className="t"><thead><tr><th>Row</th><th>PO</th><th>Design</th><th>QC date</th><th>Inspector</th><th className="num">Checked</th><th className="num">OK</th><th className="num">Repair</th><th className="num">Pending now</th><th>Status</th></tr></thead><tbody>
        {d.rows.map((r) => <tr key={r.n}><td>{r.n}</td><td>{r.po}</td><td className="mono">{r.sku}</td><td>{/^\d{4}-/.test(r.date) ? fdate(r.date) : r.date}</td><td>{r.insp_name || r.insp}</td><td className="num">{num(r.checked)}</td><td className="num">{num(r.ok)}</td><td className="num">{num(r.rej)}</td><td className="num">{r.pending != null ? num(r.pending) : '—'}</td>
          <td>{r.error ? <span className="badge b-fail">{r.error}</span> : <span className="badge b-pass">OK</span>}</td></tr>)}</tbody></table></div>
      {!good ? <Empty>No valid rows — fix the sheet and upload again.</Empty> : meta.data && <>
        <div className="f mt"><label>Reason / source *</label><div className="seg wrap">{meta.data.tags.map((t) => <button type="button" key={t} className={tag === t ? 'on' : ''} onClick={() => setTag(t)}>{t}</button>)}</div></div>
        <div className="row-end"><button className="btn" onClick={() => setD(null)}>Cancel</button><button className="btn gold" disabled={!tag || busy} onClick={commit}>{busy ? 'Saving…' : `Save ${good} QC entr${good === 1 ? 'y' : 'ies'}`}</button></div></>}</div>}
  </Page>;
}
