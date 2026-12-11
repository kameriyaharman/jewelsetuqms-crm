import { useRef, useState } from 'react';
import { fileUrl, post, upload } from '../app/api';
import { Modal, useApi, useToast } from '../app/ui';
import { fdate } from '../app/util';

const ext = (p) => (p || '').split('.').pop().toLowerCase();
const icon = (p) => (!p ? '📝' : ext(p) === 'pdf' ? '📕' : ['jpg', 'jpeg', 'png', 'webp'].includes(ext(p)) ? '🖼️' : ext(p).startsWith('xl') || ext(p) === 'csv' ? '📗' : '📘');

/** One spec sheet / PO copy opened inside the app (PDF / image inline, Excel → download). */
export function PoDocViewer({ doc, onClose }) {
  if (!doc) return null; const u = doc.path ? fileUrl(doc.path) : null; const e = ext(doc.path);
  return <Modal open wide title={doc.name || 'PO note'} onClose={onClose}>
    {doc.note && <div className="note gold mb" style={{ whiteSpace: 'pre-wrap', fontSize: 13.5 }}><b>Extra QC note:</b> {doc.note}</div>}
    {u && ['jpg', 'jpeg', 'png', 'webp'].includes(e) && <img src={u} alt={doc.name} style={{ width: '100%', borderRadius: 10, border: '1px solid var(--line)' }} />}
    {u && e === 'pdf' && <iframe title={doc.name} src={u} style={{ width: '100%', height: '70vh', border: '1px solid var(--line)', borderRadius: 10 }} />}
    {u && <div className="actions" style={{ justifyContent: 'flex-start' }}><a className="btn" href={u} target="_blank" rel="noreferrer">Open full screen</a><a className="btn" href={fileUrl(doc.path, 1)}>⬇ Download</a></div>}
  </Modal>;
}

/** List of a PO's spec sheets / PO copies (field team: view only). */
export function PoDocList({ docs, onDelete }) {
  const [v, setV] = useState(null);
  return <>{docs.map((d) => <div key={d.id} className="podoc"><button type="button" onClick={() => setV(d)}><span>{icon(d.path)}</span>
    <span className="pd-t"><b>{d.name || 'Extra QC note'}</b>{d.note && <small>{d.note}</small>}<small className="muted">{d.by_name ? d.by_name + ' · ' : ''}{fdate(d.created_at, 'd M Y')}</small></span><b>›</b></button>
    {onDelete && <button type="button" className="btn sm ghost" title="Remove" onClick={() => onDelete(d)}>✕</button>}</div>)}
    <PoDocViewer doc={v} onClose={() => setV(null)} /></>;
}

/** Admin / Back Office: attach or remove spec sheets for the PO of a job (all designs of that PO see them). */
export function PoDocsPanel({ jobId }) {
  const q = useApi('po-docs', { job: jobId }); const toast = useToast(); const fr = useRef(); const [note, setNote] = useState(''); const [busy, setBusy] = useState(false);
  if (!q.data) return null; const d = q.data;
  const add = async (files) => {
    if (!files.length && !note.trim()) { toast('Choose a file or write a note', 'err'); return; } setBusy(true);
    const fd = new FormData(); fd.append('client_id', d.client_id); fd.append('vendor_id', d.vendor_id || ''); fd.append('po_no', d.po_no); fd.append('note', note);
    files.forEach((f) => fd.append('files[]', f));
    try { const r = await upload('po-docs/add', fd); toast(r.message); setNote(''); q.reload(); } catch (e) { toast(e.message, 'err'); } setBusy(false);
  };
  const del = async (x) => { if (!window.confirm('Remove ' + (x.name || 'this note') + ' from PO ' + d.po_no + '?')) return; try { await post('po-docs/delete', { id: x.id }); q.reload(); } catch (e) { toast(e.message, 'err'); } };
  return <div>
    <p className="muted" style={{ fontSize: 12.5, marginTop: 0 }}>Optional — for vendors whose spec sheet / PO copy must be checked during QC. Linked to <b>PO {d.po_no}</b>: every design of this PO shows a <b>📄 View PO / Spec Sheet</b> button in the inspector app.</p>
    {d.docs.length ? <PoDocList docs={d.docs} onDelete={d.can_edit ? del : null} /> : <p className="muted" style={{ fontSize: 12.5 }}>No spec sheet attached (normal vendor).</p>}
    {d.can_edit && <div className="pd-add"><input type="file" ref={fr} hidden multiple accept=".pdf,.xlsx,.xls,.csv,.jpg,.jpeg,.png,.webp,.doc,.docx" onChange={(e) => { add([...e.target.files]); e.target.value = ''; }} />
      <input type="text" value={note} onChange={(e) => setNote(e.target.value)} placeholder="Extra QC note for this PO (optional)" />
      <button type="button" className="btn sm" disabled={busy} onClick={() => fr.current.click()}>+ Attach Spec Sheet / PO Copy</button>
      {note.trim() && <button type="button" className="btn sm pri" disabled={busy} onClick={() => add([])}>Save note</button>}</div>}
  </div>;
}

/** Inspector: button that appears only when the PO has documents. */
export function PoDocsButton({ docs, po, block }) {
  const [open, setOpen] = useState(false);
  if (!docs || !docs.length) return null;
  // the button sits inside clickable rows — keep its clicks (and the modal's) from opening the row
  return <span onClick={(e) => e.stopPropagation()} style={{ display: block ? 'block' : 'inline' }}><button type="button" className={'podoc-btn' + (block ? ' block' : '')} onClick={() => setOpen(true)}>📄 View PO / Spec Sheet{docs.length > 1 ? ` (${docs.length})` : ''}</button>
    <Modal open={open} title={'PO ' + po + ' · Spec sheet / PO copy'} onClose={() => setOpen(false)}><PoDocList docs={docs} /></Modal></span>;
}

/** Small 📎 trigger for list rows (QC Jobs & Assign). */
export function PoDocsTrigger({ jobId, count, po }) {
  const [open, setOpen] = useState(false);
  return <><button type="button" className={'pd-trig' + (+count ? ' has' : '')} title={+count ? `${count} spec sheet / PO copy attached` : 'Attach spec sheet / PO copy (optional)'} onClick={() => setOpen(true)}>📎{+count ? count : '+'}</button>
    <Modal open={open} title={'PO ' + po + ' · Spec sheet / PO copy'} onClose={() => setOpen(false)}>{open && <PoDocsPanel jobId={jobId} />}</Modal></>;
}
