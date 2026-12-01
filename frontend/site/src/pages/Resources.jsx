import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { Clock, Download, Eye, FileText, Lock, MessageCircle, X } from 'lucide-react';
import { get } from '../api';
import { useSite, waLink, T } from '../site';
import { Diamond } from '../icons';
import { CtaBand, useHashScroll } from '../components';
import { MagnetForm } from './Blog';
import { LOTS, AQLS, aqlPlan } from '../gx-content';

const API = (import.meta.env.BASE_URL || '/') + 'api/';
const fsize = (b) => (!b ? '' : b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');

/** ANSI/ASQ Z1.4 — General Inspection Level II, single sampling, normal inspection */
export function AqlCalc() {
  const [lot, setLot] = useState(8); const [aql, setAql] = useState(2);
  const r = aqlPlan(lot, AQLS[aql][2]);
  return <div className="gx-card gx-aql">
    <div className="hd"><div><span className="gx-eb">Interactive quality tool</span><h3>AQL sample size calculator</h3></div><span className="tagdark">ANSI/ASQ Z1.4</span></div>
    <div className="sel">
      <label><span>1. Shipment lot size (pieces)</span><select value={lot} onChange={(e) => setLot(+e.target.value)}>{LOTS.map(([l], i) => <option key={l} value={i}>{l} pieces</option>)}</select></label>
      <label><span>2. Major defect AQL</span><select value={aql} onChange={(e) => setAql(+e.target.value)}>{AQLS.map(([, l], i) => <option key={l} value={i}>{l}</option>)}</select></label>
    </div>
    <div className="res">
      <div><small>Code letter</small><b className="gold">{r.letter}</b></div>
      <div><small>Sample size</small><b>{r.n} pcs</b></div>
      <div><small>Accept lot (Ac)</small><b className="ok">≤{r.ac}</b></div>
      <div><small>Reject lot (Re)</small><b className="bad">≥{r.re}</b></div>
    </div>
    <p className="note">General Inspection Level II, single sampling, normal inspection. Critical defects (wrong karatage, sharp edges, missing hallmark) always carry AQL 0 — zero acceptance.</p>
  </div>;
}

function DocCard({ d, onGet }) {
  const { C } = useSite();
  const facts = [d.ext || 'PDF', d.pages ? d.pages + (d.pages > 1 ? ' pages' : ' page') : null, fsize(d.size)].filter(Boolean).join(' · ');
  return <article className="rx-doc" data-reveal>
    <div className="cover"><span className="sheet"><img src={(import.meta.env.BASE_URL || '/') + 'img/mark-t.png'} alt="" /><i /><i /><i /><i className="s" /></span><b>{d.ext || 'PDF'}</b></div>
    <div className="body">
      <span className="cat">{d.category}</span>
      <h3>{d.title}</h3>
      <p>{d.description}</p>
      <dl>
        <div><dt>What you get</dt><dd>{d.meta || facts}</dd></div>
        <div><dt>File</dt><dd>{d.ready ? facts : 'Being finalised by our team'}</dd></div>
        <div><dt>Access</dt><dd>{d.gated ? <><Lock size={12} /> Free — name &amp; work email</> : 'Free — direct download'}</dd></div>
      </dl>
      <div className="acts">
        {d.ready ? <>
          {!d.gated && <a className="btn btn-line btn-sm" href={API + 'site/pub/doc?id=' + d.id} target="_blank" rel="noopener"><Eye />Preview</a>}
          {d.gated ? <button className="btn btn-gold btn-sm" onClick={() => onGet(d)}><Download />Get the PDF</button>
            : <a className="btn btn-gold btn-sm" href={API + 'site/pub/doc?dl=1&id=' + d.id}><Download />Download {d.ext || 'PDF'}{d.size ? ` (${fsize(d.size)})` : ''}</a>}
        </> : <>
          <span className="soon"><Clock />Coming soon</span>
          <a className="btn btn-line btn-sm" href={waLink(C, 'Hi JEWELSETU, please send me: ' + d.title)} target="_blank" rel="noopener"><MessageCircle />Request a copy</a>
        </>}
      </div>
    </div>
  </article>;
}

export default function Resources() {
  const { C, setReport } = useSite(); const R = C.resources;
  const [docs, setDocs] = useState(null); const [tab, setTab] = useState('All'); const [gate, setGate] = useState(null);
  useHashScroll();
  useEffect(() => { get('site/pub/docs').then((r) => setDocs(r.docs || [])).catch(() => setDocs([])); }, []);
  const cats = useMemo(() => ['All', ...new Set([...(R.categories || []), ...(docs || []).map((d) => d.category)])].filter((c) => c === 'All' || (docs || []).some((d) => d.category === c)), [docs, R.categories]);
  const shown = (docs || []).filter((d) => tab === 'All' || d.category === tab);
  return <>
    <section className="phero">
      <Diamond className="dia-bg" stroke="#d9c38a" w={0.8} />
      <div className="wrap" style={{ position: 'relative' }}>
        <div className="crumb"><Link to="/">Home</Link> / <span>Resources</span></div>
        <span className="eyebrow">{R.eyebrow}</span>
        <T as="h1" text={R.title} />
        <p className="rx-intro">{R.intro}</p>
        <div className="chips">{cats.map((c) => <button key={c} className={'chip' + (tab === c ? ' on' : '')} onClick={() => setTab(c)}>{c}{c !== 'All' && <small>{(docs || []).filter((d) => d.category === c).length}</small>}</button>)}</div>
      </div>
    </section>

    <section className="sec" style={{ paddingTop: 46 }}>
      <div className="wrap">
        {!docs ? <div className="spin"><i /></div> : !shown.length ? <p className="muted">No documents in this category yet.</p>
          : <div className="rx-docs">{shown.map((d) => <DocCard key={d.id} d={d} onGet={setGate} />)}</div>}
      </div>
    </section>

    <section className="sec white" id="aql">
      <div className="wrap rx-two">
        <div data-reveal><AqlCalc /></div>
        <div data-reveal>
          <span className="eyebrow">Sample QC report</span>
          <T as="h2" className="h-sec" text={R.aql_title} />
          <p className="muted" style={{ margin: '14px 0 22px', lineHeight: 1.7 }}>{R.aql_text}</p>
          <div className="rx-sample">
            <FileText />
            <div><b>See what a JEWELSETU certificate looks like</b><small>Pre-shipment AQL certificate · checkpoint findings · lot status stamp</small></div>
          </div>
          <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', marginTop: 18 }}>
            <button className="btn btn-navy" onClick={() => setReport(true)}><Eye />Open sample certificate</button>
            <a className="btn btn-line" href={API + 'site/pub/sample-report?dl=1'}><Download />Download sample PDF</a>
          </div>
        </div>
      </div>
    </section>

    <section className="sec" style={{ paddingTop: 20 }}><div className="wrap"><CtaBand title={C.cta.services_title} text={C.cta.services_text} /></div></section>

    {gate && <div className="rx-modal" onClick={(e) => e.target === e.currentTarget && setGate(null)}>
      <div className="box">
        <button className="x" onClick={() => setGate(null)} aria-label="Close"><X /></button>
        <span className="cat">{gate.category}</span>
        <h3>{gate.title}</h3>
        <p className="muted" style={{ fontSize: 13.5 }}>{gate.meta || gate.description}</p>
        <p style={{ fontSize: 13, margin: '14px 0 10px' }}>Enter your name and work email — the download starts immediately.</p>
        <MagnetForm magnet={gate} />
      </div>
    </div>}
  </>;
}
