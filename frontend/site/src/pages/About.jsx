import { Link } from 'react-router-dom';
import { CalendarPlus, Linkedin, MapPin, Quote } from 'lucide-react';
import { useSite, T, media, plain } from '../site';
import { Icon } from '../icons';
import { CtaBand } from '../components';

const FOUNDER_IMG = (import.meta.env.BASE_URL || '/') + 'img/founder-sanket.jpg';
const initials = (n) => plain(n).split(/\s+/).filter(Boolean).map((w) => w[0]).slice(0, 2).join('').toUpperCase();

/* Founder page — portrait, story, career journey, credentials, mission. All fields: Admin → Website content → About Founder page. */
export default function About() {
  const { C, openBook } = useSite(); const A = C.about;
  const name = plain(A.name);
  const stats = Array.isArray(A.stats) ? A.stats : [];
  return <>
    <section className="fx-hero">
      <div className="wrap">
        <div className="fx-portrait" data-reveal>
          {/* founder portrait: the photo uploaded in Admin wins, else the default portrait shipped with the site */}
          {(A.photo || FOUNDER_IMG) ? <img src={A.photo ? media(A.photo) : FOUNDER_IMG} alt={name} width="960" height="1200" />
            : <div className="mono"><img src={(import.meta.env.BASE_URL || '/') + 'img/mark-t.png'} alt="" /><b>{initials(A.name)}</b><small>{name}</small></div>}
          {A.badge && <div className="yb">{A.badge}</div>}
        </div>
        <div className="fx-txt">
          <div className="crumb"><Link to="/">Home</Link> / <span>Founder</span></div>
          <span className="eyebrow">{A.eyebrow}</span>
          <T as="h1" text={A.name} />
          <p className="fx-role"><MapPin />{C.brand.city || 'Jaipur, India'} · Founder & Principal Consultant, {C.brand.name}</p>
          <p className="bio">{A.bio}</p>
          {A.quote && <blockquote><Quote />{A.quote}</blockquote>}
          <div className="acts">
            <button className="btn btn-gold" onClick={() => openBook({ message: 'I would like a consultation with ' + name + '.' })}><CalendarPlus />Book a consultation</button>
            {A.linkedin && <a className="btn btn-line" href={A.linkedin} target="_blank" rel="noopener"><Linkedin />LinkedIn profile</a>}
          </div>
        </div>
      </div>
      {stats.length > 0 && <div className="wrap"><div className="fx-stats">{stats.map((s, i) => <div key={i}><b>{s.value}</b><small>{s.label}</small></div>)}</div></div>}
    </section>

    <section className="sec white">
      <div className="wrap fx-two">
        <div>
          <span className="eyebrow">Career journey</span>
          <h2 className="h-sec">Two decades inside <em className="g">jewellery quality</em></h2>
          <ol className="fx-tl">{(A.timeline || []).map((t, i) => <li key={i} className={t.current ? 'cur' : ''} data-reveal>
            <span className="dot" /><small>{t.period}{t.current ? <em>Current</em> : null}</small><b>{t.role}</b>{t.detail && <p>{t.detail}</p>}
          </li>)}</ol>
        </div>
        <div>
          <span className="eyebrow">Verified credentials</span>
          <h2 className="h-sec">Certified to the <em className="g">global standard</em></h2>
          <div className="fx-certs">{(A.certs || []).map((c, i) => <div key={i} data-reveal><span className="ic"><Icon name={c.icon} /></span><div><b>{c.title}</b><small>{c.issuer}</small></div></div>)}</div>
          {A.mission && <div className="fx-mission" data-reveal><small>Our mission</small><p>{A.mission}</p></div>}
        </div>
      </div>
    </section>

    <section className="sec" style={{ paddingTop: 20 }}><div className="wrap"><CtaBand title={C.cta.services_title} text={C.cta.services_text} /></div></section>
  </>;
}
