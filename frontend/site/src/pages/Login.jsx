import { Link } from 'react-router-dom';
import { ArrowRight, Briefcase, Factory, FileText, LayoutDashboard, Lock, ShieldCheck, Smartphone, UserCheck } from 'lucide-react';
import { ERP_LOGIN } from '../gx';

const ADMIN = (import.meta.env.BASE_URL || '/') + 'admin';
const APK = (import.meta.env.BASE_URL || '/') + 'downloads/jewelsetu-qtrack.apk';

/* One door for everybody who signs in: three Q-Track roles + the website CMS. */
const DOORS = [
  { icon: Briefcase, who: 'Clients', sub: 'Buying houses · brands · retailers', href: ERP_LOGIN, cta: 'Client login',
    can: ['Raise inspection requests & upload POs', 'Live lot status, photos & certificates', 'Approve / hold shipments'] },
  { icon: Factory, who: 'Vendors', sub: 'Manufacturers · exporters', href: ERP_LOGIN, cta: 'Vendor login',
    can: ['Inspection schedule & slots', 'Reply to CAPA actions', 'Download your QC reports'] },
  { icon: UserCheck, who: 'JEWELSETU team', sub: 'Inspectors · QC managers · back office', href: ERP_LOGIN, cta: 'Team login', app: true,
    can: ['Check-in, inspections & photo upload', 'Assign jobs, review & approve reports', 'Attendance, payroll & MIS'] },
];

export default function Login() {
  return <div className="lgx">
    <section className="lgx-hero jx-pattern">
      <div className="gx-wrap">
        <span className="gx-pill"><Lock size={13} />Secure sign-in</span>
        <h1>Login to <em>JEWELSETU</em></h1>
        <p>Choose who you are. Clients, vendors and the JEWELSETU team sign in to the Q-TRACK quality portal; the website admin manages pages, PDFs, articles and client credentials.</p>
      </div>
    </section>
    <section className="gx-wrap lgx-grid">
      {DOORS.map((d) => <div key={d.who} className="lgx-card" data-reveal>
        <span className="ic"><d.icon /></span>
        <small>Q-TRACK portal</small>
        <h2>{d.who}</h2><p className="sub">{d.sub}</p>
        <ul>{d.can.map((c) => <li key={c}>{c}</li>)}</ul>
        <a className="gx-btn gx-dark" href={d.href}>{d.cta}<ArrowRight /></a>
        {d.app && <a className="lgx-app" href={APK}><Smartphone size={15} />Android app for field inspectors</a>}
      </div>)}
      <div className="lgx-card admin" data-reveal>
        <span className="ic"><LayoutDashboard /></span>
        <small>Website admin (CMS)</small>
        <h2>Website admin</h2><p className="sub">Super Admin · Back Office</p>
        <ul><li>Knowledge Hub articles &amp; blog</li><li>PDF manuals, charts &amp; sample reports</li><li>Client credentials, testimonials &amp; FAQs</li><li>Founder profile, home page text &amp; enquiries</li></ul>
        <a className="gx-btn gx-gold" href={ADMIN}>Open website admin<ArrowRight /></a>
      </div>
    </section>
    <section className="gx-wrap lgx-foot">
      <span><ShieldCheck size={16} />256-bit SSL · role-based access · data hosted in India</span>
      <span><FileText size={16} />Have a certificate number? <Link to="/verify">Verify a report</Link></span>
      <span>New buyer or vendor? <Link to="/book">Request Q-Track onboarding</Link></span>
    </section>
  </div>;
}
