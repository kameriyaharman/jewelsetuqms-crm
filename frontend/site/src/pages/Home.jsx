import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowRight, Check, CheckCircle2, ChevronDown, ClipboardList, ExternalLink, FileText, LogIn, MapPin, Quote, ShieldCheck, Star } from 'lucide-react';
import { get } from '../api';
import { useSite, T } from '../site';
import { Icon } from '../icons';
import { CountUp } from '../motion';
import { ArrowLink, CtaBand, PostCard } from '../components';
import { ERP_LOGIN } from '../gx';
import HeroArt from './HeroArt';

const pad = (i) => String(i + 1).padStart(2, '0');
const list = (a) => (Array.isArray(a) ? a : []);

/* Home — "Best Hybrid" layout (Dec 2026 brief). Every text, card and list below comes from Admin → Website content. */
export default function Home() {
  const { C, openBook, setReport } = useSite();
  const H = C.hero; const A = C.advantage; const P = C.pillars; const I = C.impact; const M = C.method; const Q = C.qtrack_home; const F = C.faqs;
  const [posts, setPosts] = useState(null);
  const [open, setOpen] = useState(0);
  useEffect(() => { get('site/pub/posts', { limit: 3 }).then((r) => setPosts(r.posts || [])).catch(() => setPosts([])); }, []);
  const featured = Number(P.featured ?? 1);

  return <div className="hx">
    {/* 1 · HERO — clean cream + architectural grid, wireframe diamond with 4 technical cards, floating KPI card */}
    <section className="hero hx-hero">
      <div className="wrap">
        <div>
          <span className="eyebrow">{H.eyebrow}</span>
          <T as="h1" text={H.title} anim />
          <p className="lead">{H.subtitle}</p>
          <div className="ctas">
            <button className="btn btn-gold btn-lg" onClick={() => openBook()}><ClipboardList />{H.cta_primary}</button>
            <button className="btn btn-line btn-lg" onClick={() => setReport(true)}><FileText />{H.cta_secondary}</button>
          </div>
          <div className="cities"><MapPin />On-ground in {list(C.brand.cities).map((c, i) => <span key={c} style={{ display: 'contents' }}>{i > 0 && <i />}<b>{c}</b></span>)}</div>
          <div className="hx-ticks">{list(H.ticks).map((t) => <span key={t}><CheckCircle2 />{t}</span>)}</div>
        </div>
        <HeroArt badges={list(H.badges)} />
      </div>
      <div className="wrap plain"><div className="stats hx-kpi">
        {list(H.kpis).map((s, i) => <div key={i}><div className={'v' + (/^\d/.test(s.value) ? '' : ' txt')}><CountUp value={s.value} />{s.suffix && <sup>{s.suffix}</sup>}</div><div className="l">{s.label}</div></div>)}
      </div></div>
      <div className="hero-pad" />
    </section>

    {/* 2 · WHY GLOBAL BRANDS TRUST JEWELSETU — four advantages with proof tags + accreditation strip */}
    <section className="sec white" id="why">
      <div className="wrap">
        <div className="hx-head center"><span className="eyebrow">{A.eyebrow}</span><T as="h2" className="h-sec" text={A.title} /><p>{A.intro}</p></div>
        <div className="hx-adv">{list(A.items).map((p, i) => <div key={i} className="hx-adv-c" data-reveal>
          <span className="ic"><Icon name={p.icon} /></span>
          <small>Advantage {pad(i)}</small><h3>{p.title}</h3><p>{p.text}</p>
          {p.tag && <span className="tag"><Check />{p.tag}</span>}
        </div>)}</div>
        <div className="hx-acc" data-reveal>
          <span className="lbl"><ShieldCheck />{A.certs_title}</span>
          <div>{list(A.certs).map((c, i) => <span key={i}><Icon name={c.icon} />{c.title}</span>)}</div>
        </div>
      </div>
    </section>

    {/* 3 · SERVICES OVERVIEW — four clean cards, one dark featured card, each deep-links to /services */}
    <section className="sec" id="services">
      <div className="wrap">
        <div className="sec-head"><div><span className="eyebrow">{P.eyebrow}</span><T as="h2" className="h-sec" text={P.title} /></div><p>{P.intro}</p></div>
        <div className="pillars hx-svc">{list(P.items).map((p, i) => <Link key={i} to={'/services#' + ({ tpq: 'inspections', qms: 'qms-retainers' }[p.anchor] || p.anchor || '')} className={'pcard' + (i === featured ? ' dark' : '')} data-reveal>
          <span className="ico"><Icon name={p.icon} /></span><h3>{p.title}</h3><p>{p.text}</p>
          <ul>{list(p.points).map((x) => <li key={x}><Check />{x}</li>)}</ul>
          <span className="link-gold">Explore<ArrowRight /></span></Link>)}</div>
      </div>
    </section>

    {/* 4 · CLIENT CREDENTIALS — NDA-safe case results + testimonials */}
    <section className="sec white" id="impact">
      <div className="wrap">
        <div className="sec-head"><div><span className="eyebrow">{I.eyebrow}</span><T as="h2" className="h-sec" text={I.title} /></div>
          <p className="hx-nda"><ShieldCheck />{I.note}</p></div>
        <div className="hx-cases">{list(I.cases).map((c, i) => <article key={i} className="hx-case" data-reveal>
          <div className="top"><span className={'tag ' + (c.tone || 'gold')}>{c.tag}</span><small>{c.place}</small></div>
          <h3>{c.title}</h3><p className="sub">{c.sub}</p><p>{c.text}</p>
          <div className="res"><CheckCircle2 />{c.result}</div>
        </article>)}</div>
        <div className="hx-tests">{list(I.testimonials).map((t, i) => <figure key={i} data-reveal>
          <div className="top"><Quote className="qm" /><span>{[0, 1, 2, 3, 4].map((s) => <Star key={s} />)}</span></div>
          <blockquote>“{t.quote}”</blockquote>
          <figcaption><b>{t.name}</b><small>{t.org}</small></figcaption>
        </figure>)}</div>
      </div>
    </section>

    {/* 5 · PATH TO PERFECTION + SETU PHILOSOPHY */}
    <section className="sec cream" id="method">
      <div className="wrap">
        <div className="hx-head center"><span className="eyebrow">{M.eyebrow}</span><T as="h2" className="h-sec" text={M.title} /><p>{M.intro}</p></div>
        <div className="hx-path">{list(M.steps).map((s, i) => <div key={i} data-reveal><span className="n">{pad(i)}</span><h3>{s.title}</h3><p>{s.text}</p></div>)}</div>
        <div className="hx-phil" data-reveal>
          <div className="hd"><span className="eyebrow">{M.phil_eyebrow}</span><T as="h2" className="h-sec" text={M.phil_title} /><p>{M.phil_intro}</p></div>
          <div className="grid">{list(M.values).map((v, i) => <div key={i}><h4><span>{pad(i)}</span>{v.title}</h4><p>{v.text}</p></div>)}</div>
        </div>
      </div>
    </section>

    {/* 6 · Q-TRACK — live traceability */}
    <section className="hx-q" id="qtrack">
      <div className="wrap">
        <div className="hd">
          <div><span className="eyebrow">{Q.eyebrow}</span><T as="h2" className="h-sec" text={Q.title} /><p>{Q.text}</p></div>
          <a className="btn btn-gold" href={ERP_LOGIN}><LogIn />{Q.button}</a>
        </div>
        <div className="steps4">{list(Q.steps).map((s, i) => <div key={i} data-reveal><span className="n"><Icon name={s.icon} /></span><small>Step {pad(i)}</small><h3>{s.title}</h3><p>{s.text}</p></div>)}</div>
        <div className="portals">{list(Q.portals).map((p, i) => <a key={i} href={ERP_LOGIN}><div><small>{p.kicker}</small><b>{p.title}</b></div><ExternalLink /></a>)}</div>
      </div>
    </section>

    {/* 7 · KNOWLEDGE HUB — latest technical insights */}
    <section className="sec white" id="insights">
      <div className="wrap">
        <div className="sec-head" style={{ marginBottom: 22 }}><div><span className="eyebrow">{C.blog.eyebrow}</span><T as="h2" className="h-sec" text={C.blog.home_title} /></div>
          <ArrowLink to="/blog">View all articles</ArrowLink></div>
        {posts && posts.length > 0 && <div className="posts">{posts.map((p, i) => <PostCard key={p.id} p={p} i={i} />)}</div>}
      </div>
    </section>

    {/* 8 · FAQ (also published as FAQPage schema for Google & AI answers) */}
    <section className="sec cream" id="faqs">
      <div className="wrap hx-faq-wrap">
        <div className="hx-head"><span className="eyebrow">{F.eyebrow}</span><T as="h2" className="h-sec" text={F.title} /><p>{F.intro}</p>
          <button className="btn btn-line" onClick={() => openBook()}>Ask your own question<ArrowRight /></button></div>
        <div className="hx-faqs">{list(F.items).map((f, i) => <div key={i} className={'hx-faq' + (open === i ? ' open' : '')}>
          <button onClick={() => setOpen(open === i ? -1 : i)} aria-expanded={open === i}><h3>{f.q}</h3><ChevronDown /></button>
          <div className="a"><p>{f.a}</p></div>
        </div>)}</div>
      </div>
    </section>

    {/* 9 · CTA */}
    <section className="sec white hx-cta"><div className="wrap"><CtaBand title={C.cta.title} text={C.cta.text} /></div></section>
  </div>;
}
