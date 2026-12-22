import { useState } from 'react';
import { post } from '../app/api';
import { Empty, useToast } from '../app/ui';
import { num } from '../app/util';

const TEAL = '#0f766e', RED = '#dc5252', GOLD = '#c9a24b', GRID = '#e6e9ee', MUTED = '#7a858c';
const p1 = (v) => Number(v || 0).toFixed(1);
const short = (t, n) => (t.length > n ? t.slice(0, n - 1) + '…' : t);

function Legend({ items }) {
  return <div className="chleg">{items.map(([l, c]) => <span key={l}><i style={{ background: c }} />{l}</span>)}</div>;
}

/** FPY % vs Rejection % — one point per day / week / month */
function TrendChart({ t }) {
  const rows = t.rows; const W = 460, H = 200, L = 34, R = 22, T = 10, B = 26, pw = W - L - R, ph = H - T - B;
  if (!rows.length) return <Empty>No inspections.</Empty>;
  const x = (i) => L + (rows.length > 1 ? (i * pw) / (rows.length - 1) : pw / 2); const y = (v) => T + ph - (ph * Math.max(0, Math.min(100, v))) / 100;
  const every = Math.max(1, Math.ceil(rows.length / 8));
  const line = (k, c) => <g key={k}><polyline fill="none" stroke={c} strokeWidth="2.2" points={rows.map((r, i) => `${x(i)},${y(r[k])}`).join(' ')} />
    {rows.map((r, i) => <circle key={i} cx={x(i)} cy={y(r[k])} r="3.4" fill="#fff" stroke={c} strokeWidth="2"><title>{`${r.l}: ${p1(r[k])}%`}</title></circle>)}</g>;
  return <><Legend items={[['FPY %', TEAL], ['Rejection %', RED]]} /><svg viewBox={`0 0 ${W} ${H}`} className="chsvg">
    {[0, 20, 40, 60, 80, 100].map((g) => <g key={g}><line x1={L} x2={W - R} y1={y(g)} y2={y(g)} stroke={GRID} /><text x={L - 5} y={y(g) + 3} textAnchor="end" fontSize="9" fill={MUTED}>{g}%</text></g>)}
    {rows.map((r, i) => (i % every === 0 || i === rows.length - 1) && <text key={i} x={x(i)} y={H - 8} textAnchor="middle" fontSize="9" fill={MUTED}>{r.l}</text>)}
    {line('fpy', TEAL)}{line('rate', RED)}</svg></>;
}

function ParetoChart({ p }) {
  if (!p.length) return <Empty>No defects recorded.</Empty>;
  const max = Math.max(...p.map((r) => r.qty));
  return <div className="chbars">{p.map((r, i) => <div key={r.type} className="chb" title={`${r.type}: ${r.qty} pcs · ${p1(r.pct)}% of defects`}>
    <span>{short(r.type, 30)}</span><div><i style={{ width: Math.max(2, (r.qty * 100) / max) + '%', background: i ? GOLD : '#b08428' }} /></div><b>{num(r.qty)}</b></div>)}</div>;
}

function VendorChart({ v }) {
  if (!v.length) return <Empty>No vendors.</Empty>;
  const W = 460, H = 200, L = 40, R = 8, T = 16, B = 26, pw = W - L - R, ph = H - T - B;
  const max = Math.max(1, ...v.map((r) => r.acc + r.rej)); const mag = 10 ** Math.floor(Math.log10(max)); const top = Math.ceil(max / mag) * mag;
  const slot = pw / v.length, bw = Math.min(60, slot * 0.6); const h = (q) => (ph * q) / top;
  return <><Legend items={[['Accepted', TEAL], ['Rejected / repair', RED]]} /><svg viewBox={`0 0 ${W} ${H}`} className="chsvg">
    {[0, 1, 2, 3, 4].map((g) => <g key={g}><line x1={L} x2={W - R} y1={T + ph - (ph * g) / 4} y2={T + ph - (ph * g) / 4} stroke={GRID} /><text x={L - 5} y={T + ph - (ph * g) / 4 + 3} textAnchor="end" fontSize="9" fill={MUTED}>{num(Math.round((top * g) / 4))}</text></g>)}
    {v.map((r, i) => { const x = L + slot * i + (slot - bw) / 2, y0 = T + ph; return <g key={r.name}><title>{`${r.name}: ${num(r.acc)} accepted · ${num(r.rej)} rejected / repair · ${p1(r.rate)}%`}</title>
      <rect x={x} y={y0 - h(r.acc)} width={bw} height={h(r.acc)} fill={TEAL} rx="2" /><rect x={x} y={y0 - h(r.acc) - h(r.rej)} width={bw} height={h(r.rej)} fill={RED} rx="2" />
      <rect x={x + bw / 2 - 19} y={y0 - h(r.acc) - h(r.rej) - 15} width="38" height="12" rx="6" fill={r.rate > 5 ? '#fde2e2' : '#e6f3f1'} /><text x={x + bw / 2} y={y0 - h(r.acc) - h(r.rej) - 6} textAnchor="middle" fontSize="8.5" fontWeight="700" fill={r.rate > 5 ? '#b0303f' : TEAL}>{p1(r.rate)}%</text>
      <text x={x + bw / 2} y={H - 8} textAnchor="middle" fontSize="9" fill="#33434c">{short(r.name.toUpperCase(), Math.max(6, Math.floor(slot / 6)))}</text></g>; })}</svg></>;
}

function OutcomeChart({ o }) {
  const parts = [['Accepted', o.acc, TEAL], ['Repairable', o.repair, GOLD], ['Hard reject', o.hard, RED]]; const tot = parts.reduce((a, p) => a + p[1], 0);
  if (!tot) return <Empty>No inspections.</Empty>;
  const R0 = 70, r0 = 44, cx = 90, cy = 90; let a = -Math.PI / 2;
  const arcs = parts.filter((p) => p[1] > 0).map(([l, v, c]) => { const sw = Math.min(2 * Math.PI - 0.0001, (2 * Math.PI * v) / tot); const a2 = a + sw; const lg = sw > Math.PI ? 1 : 0;
    const P = (r, t) => `${cx + r * Math.cos(t)},${cy + r * Math.sin(t)}`; const d = `M${P(R0, a)} A${R0},${R0} 0 ${lg} 1 ${P(R0, a2)} L${P(r0, a2)} A${r0},${r0} 0 ${lg} 0 ${P(r0, a)}Z`; a = a2; return <path key={l} d={d} fill={c}><title>{`${l}: ${num(v)} pcs`}</title></path>; });
  return <div className="chdonut"><svg viewBox="0 0 180 180" width="170">{arcs}<text x={cx} y={cy + 2} textAnchor="middle" fontSize="17" fontWeight="700" fill="#1d2b33">{p1((o.acc * 100) / tot)}%</text><text x={cx} y={cy + 16} textAnchor="middle" fontSize="8.5" fill={MUTED}>accepted</text></svg>
    <div>{parts.map(([l, v, c]) => <div key={l} className="chdl"><i style={{ background: c }} /><b>{l}</b><small>{num(v)} pcs · {((v * 100) / tot).toFixed(2)}%</small></div>)}
      <small className="muted">Hard reject = rejected pcs on lots finally judged FAIL.</small></div></div>;
}

/** 4 charts that follow the page filters (client, vendor, inspector, scope, date range) */
export function ChartGrid({ d }) {
  const C = d.charts;
  return <div className="chgrid mb">
    <div className="card chcard"><h3>FPY % vs Rejection % trend <small>· by {C.trend.unit}</small></h3><TrendChart t={C.trend} /></div>
    <div className="card chcard"><h3>Defect Pareto <small>· top {C.pareto.length}</small></h3><ParetoChart p={C.pareto} /></div>
    <div className="card chcard"><h3>Vendor comparison</h3><VendorChart v={C.vendors} /></div>
    <div className="card chcard"><h3>Inspection outcome</h3><OutcomeChart o={C.outcome} /></div>
  </div>;
}

/** Part A — auto key findings; Part B — Admin notes saved per client + vendor + period */
export function ActionPlan({ d, F, reload }) {
  const toast = useToast(); const n = d.notes || {}; const [ed, setEd] = useState(null); const [busy, setBusy] = useState(false);
  const save = async () => { setBusy(true); try { const r = await post('mis/notes', { ...F, ...ed }); toast(r.message); setEd(null); reload(); } catch (e) { toast(e.message, 'err'); } setBusy(false); };
  const B = [['issues', 'Key issues faced'], ['recommend', 'Recommendations'], ['action', 'Action plan & owner']];
  return <div className="card"><div className="card-h"><h2>Consolidated Quality Summary &amp; Action Plan</h2>
    {d.can_notes && !ed && <button className="btn sm gold" onClick={() => setEd({ issues: n.issues || '', recommend: n.recommend || '', action: n.action || '' })}>✎ Edit notes (Admin)</button>}</div>
    <div className="grid g2">
      <div className="apbox"><h4>Auto-generated key findings</h4><ul>{d.findings.map((f, i) => <li key={i}>{f}</li>)}</ul></div>
      <div className="apbox"><h4>JEWELSETU recommendations &amp; next action plan</h4>
        {ed ? <>{B.map(([k, l]) => <div className="f" key={k}><label>{l}</label><textarea rows={2} value={ed[k]} onChange={(e) => setEd({ ...ed, [k]: e.target.value })} /></div>)}
          <small className="muted">Saved for: {d.label}. Printed in the Executive PDF for this client / vendor / period.</small>
          <div className="row-end"><button className="btn sm" onClick={() => setEd(null)}>Cancel</button><button className="btn sm pri" disabled={busy} onClick={save}>Save</button></div></>
          : !d.notes ? <p className="muted" style={{ margin: 0 }}>{d.can_notes ? 'No notes yet for this client / vendor / period — click “Edit notes”.' : 'No notes added for this period yet.'}</p>
            : <ul>{B.map(([k, l]) => n[k] && <li key={k}><b>{l}:</b> {n[k]}</li>)}<li className="muted" style={{ listStyle: 'none', fontSize: 11.5 }}>— {n.by}</li></ul>}</div>
    </div></div>;
}
