import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Page } from '../app/Layout';
import { post } from '../app/api';
import { useAuth } from '../app/auth';
import { Badge, Empty, Loader, Modal, useApi, useToast, Thumb, Paged } from '../app/ui';
import { fdate, fdt, num, pct } from '../app/util';

/** a row can be bulk-approved when the system gave a clear PASS/FAIL and the inspector did not mark something else */
const bulkOk = (r) => r.status !== 'RETURNED' && ['PASS', 'FAIL'].includes(r.system_result) && (!r.inspector_result || r.inspector_result === r.system_result);

export default function Review() {
  const q = useApi('review'); const toast = useToast(); const { refresh } = useAuth();
  const [sel, setSel] = useState([]); const [conf, setConf] = useState(false); const [note, setNote] = useState('');
  const [run, setRun] = useState(null); // { total, done, ok: [], skip: [] }
  const toggle = (id) => setSel((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));
  const go = async () => {
    setConf(false); const ids = [...sel]; const st = { total: ids.length, done: 0, ok: [], skip: [] }; setRun({ ...st });
    // small batches: every approval makes a locked PDF, so keep each request short
    for (let i = 0; i < ids.length; i += 4) {
      try { const r = await post('review/bulk', { ids: ids.slice(i, i + 4), note }); st.ok.push(...r.done); st.skip.push(...r.skipped); }
      catch (e) { ids.slice(i, i + 4).forEach((id) => st.skip.push({ id, sku: '#' + id, why: e.message })); }
      st.done = Math.min(ids.length, i + 4); setRun({ ...st });
    }
    setSel([]); setNote(''); q.reload(); refresh();
    toast(`${st.ok.length} approved${st.skip.length ? ` · ${st.skip.length} need individual review` : ''}`, st.skip.length ? 'warn' : 'ok');
  };
  return <Page title="Pending Review" sub="Submitted inspections waiting for QC manager review, approval or return">
    <Loader q={q}>{(d) => { const eligible = d.rows.filter(bulkOk); const chosen = d.rows.filter((r) => sel.includes(r.id));
      const allOn = eligible.length > 0 && eligible.every((r) => sel.includes(r.id));
      return <>
        {!!d.rows.length && <div className="card rvbar"><label className="bk-all"><input type="checkbox" checked={allOn} disabled={!eligible.length} onChange={() => setSel(allOn ? [] : eligible.map((r) => r.id))} /> Select all ready ({eligible.length})</label>
          <span className="muted">{sel.length ? <><b>{sel.length}</b> selected · {chosen.filter((r) => r.system_result === 'PASS').length} PASS · {chosen.filter((r) => r.system_result === 'FAIL').length} FAIL</> : 'Tick inspections to approve them together with their system result.'}</span>
          <span className="right actions">{sel.length > 0 && <button className="btn ghost" onClick={() => setSel([])}>Clear</button>}
            <button className="btn gold" disabled={!sel.length || !!(run && run.done < run.total)} onClick={() => setConf(true)}>✓ Approve selected ({sel.length})</button></span></div>}
        <div className="card">{!d.rows.length ? <Empty>Nothing waiting for review. 🎉</Empty> : <Paged rows={d.rows} per={50} label="inspections">{(pr) => <div className="tbl-wrap"><table className="t"><thead><tr><th style={{ width: 30 }}></th><th>Job</th><th>SKU</th><th>Client</th><th>Vendor</th><th>Inspector</th><th className="num">Inspected</th><th className="num">Rej/Repair</th><th>System</th><th>Photos</th><th>Submitted</th><th>Status</th><th></th></tr></thead><tbody>
          {pr.map((r) => { const ok = bulkOk(r); return <tr key={r.id} className={sel.includes(r.id) ? 'sel' : ''}>
            <td>{ok ? <input type="checkbox" checked={sel.includes(r.id)} onChange={() => toggle(r.id)} /> : <span className="muted" title={r.status === 'RETURNED' ? 'Returned to inspector' : 'Needs individual review (system result unclear or inspector marked a different result)'}>—</span>}</td>
            <td className="mono"><Link to={'/request/' + r.jid}>{r.job_no}</Link></td><td><div className="skucell"><Thumb src={r.img} size={40} alt={r.sku} /><span className="mono strong">{r.sku}</span>{+r.express ? <span className="badge b-pending" title="Express QC — steps 3–6 skipped">⚡</span> : null}</div></td><td>{r.client_code}</td><td>{r.vendor_name}</td><td>{r.insp_code}</td>
            <td className="num">{num(r.inspected_qty)}</td><td className="num">{num(r.rejected_qty)} <small>({pct(r.rejected_qty, r.inspected_qty)})</small></td><td><Badge s={r.system_result || 'PENDING'} />{r.inspector_result && r.inspector_result !== r.system_result ? <small className="muted"><br />insp: {r.inspector_result}</small> : null}</td><td>{r.nph}</td><td>{fdt(r.submitted_at)}</td>
            <td><Badge s={r.status} />{+r.return_count ? <small> ×{r.return_count}</small> : null}</td>
            <td><Link className={'btn sm ' + (r.status !== 'RETURNED' ? 'pri' : '')} to={'/review/' + r.id}>{r.status !== 'RETURNED' ? 'Review' : 'View'}</Link></td></tr>; })}</tbody></table></div>}</Paged>}</div>
        {!!d.concessions.length && <div className="card"><h2 className="mb">Waiting for client concession decision</h2><table className="t"><thead><tr><th>Report</th><th>Client</th><th>Vendor</th><th>SKU</th><th>Reply by</th></tr></thead><tbody>
          {d.concessions.map((c) => <tr key={c.id}><td><Link className="mono" to={'/report/' + c.id}>{c.report_no}</Link></td><td>{c.client_code}</td><td>{c.vendor_name}</td><td><div className="skucell"><Thumb src={c.img} size={34} alt={c.sku} /><span className="mono">{c.sku}</span></div></td><td>{fdate(c.concession_due)}</td></tr>)}</tbody></table></div>}
        <Modal open={conf} title={`Approve ${sel.length} inspection(s)?`} onClose={() => setConf(false)}>
          <p>Each one is approved with its <b>system result</b> ({chosen.filter((r) => r.system_result === 'PASS').length} PASS · {chosen.filter((r) => r.system_result === 'FAIL').length} FAIL). Locked PDF reports are generated and sent as in single approval. FAIL lots also open a CAPA task.</p>
          <div className="f"><label>Manager note (optional, printed on every report)</label><textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Reviewed photos and quantities — approved" /></div>
          <div className="row-end"><button className="btn" onClick={() => setConf(false)}>Cancel</button><button className="btn gold" onClick={go}>Approve {sel.length}</button></div></Modal>
        <Modal open={!!run} title={run && run.done < run.total ? 'Approving…' : 'Bulk approval done'} onClose={() => run && run.done >= run.total && setRun(null)}>{run && <>
          <div className="bk-prog"><i style={{ width: (run.done * 100) / run.total + '%' }} /></div><p className="muted">{run.done} of {run.total} processed — {run.done < run.total ? 'please keep this page open.' : 'finished.'}</p>
          {run.ok.length > 0 && <p>✓ <b>{run.ok.length}</b> approved: {run.ok.map((x) => `${x.sku} (${x.result})`).join(', ')}</p>}
          {run.skip.length > 0 && <div className="note rose"><b>{run.skip.length} need individual review:</b>{run.skip.map((x) => <div key={x.id}><Link to={'/review/' + x.id}>{x.sku}</Link> — {x.why}</div>)}</div>}
          {run.done >= run.total && <div className="row-end"><button className="btn pri" onClick={() => setRun(null)}>Close</button></div>}</>}</Modal>
      </>; }}</Loader>
  </Page>;
}
