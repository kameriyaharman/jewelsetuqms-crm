import { useState } from 'react';
import { apiUrl } from '../app/api';
import { Modal, Sel, useApi } from '../app/ui';

/** Admin: complete data workbook (jobs, designs, QC lots, defects) + "Data checks" sheet that lists gaps */
export function DataExportButton({ className = 'btn' }) {
  const [open, setOpen] = useState(false); const opts = useApi('options');
  const [f, setF] = useState({ from: '', to: '', client: '', vendor: '' }); const set = (k, v) => setF((x) => ({ ...x, [k]: v }));
  const o = opts.data || { clients: [], vendors: [] };
  return <>
    <button className={className} onClick={() => setOpen(true)}>⬇ Complete data</button>
    {open && <Modal open title="Complete data download (Excel)" onClose={() => setOpen(false)}>
      <p className="muted" style={{ marginTop: 0, fontSize: 12.5 }}>One workbook with every <b>job</b>, <b>design</b>, <b>QC lot</b> and <b>defect</b>. The first sheet, <b>Data checks</b>, lists anything that looks missed: image file missing, design without image, balance qty with no open lot, approved lot without PDF, lots waiting in review, unassigned jobs, qty mismatch, jobs that can be closed. Leave dates empty for all data.</p>
      <div className="tf2"><div className="f"><label>From</label><input type="date" value={f.from} onChange={(e) => set('from', e.target.value)} /></div>
        <div className="f"><label>To</label><input type="date" value={f.to} onChange={(e) => set('to', e.target.value)} /></div></div>
      <div className="tf2"><div className="f"><label>Client</label><Sel value={f.client} onChange={(v) => set('client', v)} options={(o.clients || []).map((c) => [c.id, c.code + ' · ' + c.name])} blank="All clients" /></div>
        <div className="f"><label>Vendor</label><Sel value={f.vendor} onChange={(v) => set('vendor', v)} options={(o.vendors || []).map((v) => [v.id, v.name])} blank="All vendors" /></div></div>
      <div className="row-end"><button className="btn" onClick={() => setOpen(false)}>Cancel</button><a className="btn gold" href={apiUrl('data/export', f)} onClick={() => setTimeout(() => setOpen(false), 400)}>⬇ Download Excel</a></div>
    </Modal>}
  </>;
}
