import { lazy, Suspense, useEffect } from 'react';
import { Outlet, Route, Routes, useLocation } from 'react-router-dom';
import { useSite } from './site';
import { WhatsAppFab, MobileCta, Spinner } from './components';
import { GxHeader, GxFooter } from './gx';
import { BookModal, ReportModal } from './modals';
import { Cursor, useMotion } from './motion';
import Home from './pages/Home';
import Services from './pages/Services';
import QTrack from './pages/QTrack';
import Blog from './pages/Blog';
import Article from './pages/Article';
import About from './pages/About';
import NotFound, { Verify } from './pages/NotFound';
import Login from './pages/Login';
import Resources from './pages/Resources';

/** Content protection on the public site: no text selection, right-click, copy, drag or view-source shortcuts
 *  (form fields keep normal copy / paste). It stops casual copy-paste; nothing on the web can stop a screenshot. */
function useProtect() {
  useEffect(() => {
    const field = (t) => t && t.closest && t.closest('input, textarea, select, [contenteditable="true"]');
    const block = (e) => { if (!field(e.target)) e.preventDefault(); };
    const keys = (e) => {
      const k = (e.key || '').toLowerCase(); const mod = e.ctrlKey || e.metaKey;
      if ((mod && ['u', 's'].includes(k)) || (mod && e.shiftKey && ['i', 'j', 'c'].includes(k)) || k === 'f12') { e.preventDefault(); return; }
      if (mod && ['c', 'x', 'a'].includes(k) && !field(e.target)) e.preventDefault();
    };
    document.body.classList.add('protect');
    ['contextmenu', 'copy', 'cut', 'dragstart', 'selectstart'].forEach((t) => document.addEventListener(t, block));
    document.addEventListener('keydown', keys);
    return () => { document.body.classList.remove('protect'); ['contextmenu', 'copy', 'cut', 'dragstart', 'selectstart'].forEach((t) => document.removeEventListener(t, block)); document.removeEventListener('keydown', keys); };
  }, []);
}

const Admin = lazy(() => import('./admin/Admin'));

function Public() {
  const { C, book, report, setReport } = useSite();
  const loc = useLocation();
  useEffect(() => { if (new URLSearchParams(loc.search).get('preview') === 'qc-report') setReport(true); }, [loc.search]); // eslint-disable-line
  useEffect(() => { if (!loc.hash) window.scrollTo(0, 0); }, [loc.pathname]);
  useEffect(() => { if (loc.hash) { const el = document.getElementById(loc.hash.slice(1)); if (el) setTimeout(() => el.scrollIntoView({ behavior: 'smooth' }), 80); } }, [loc.hash]);
  useMotion(loc.pathname);
  useProtect();
  if (!C) return <Spinner />;
  return <>
    <Cursor />
    <GxHeader />
    <main key={loc.pathname} className="page-in"><Outlet /></main>
    <GxFooter />
    <WhatsAppFab />
    <MobileCta />
    {book && <BookModal />}
    {report && <ReportModal />}
  </>;
}
function BookRoute() { const { openBook } = useSite(); useEffect(() => { openBook(); }, []); return <Home />; } // eslint-disable-line

export default function App() {
  return <Routes>
    <Route path="/admin/*" element={<Suspense fallback={<Spinner />}><Admin /></Suspense>} />
    <Route element={<Public />}>
      <Route index element={<Home />} />
      <Route path="services" element={<Services />} />
      <Route path="q-track" element={<QTrack />} />
      <Route path="blog" element={<Blog />} />
      <Route path="blog/:slug" element={<Article />} />
      <Route path="about" element={<About />} />
      <Route path="resources" element={<Resources />} />
      <Route path="login" element={<Login />} />
      <Route path="verify" element={<Verify />} />
      <Route path="book" element={<BookRoute />} />
      <Route path="*" element={<NotFound />} />
    </Route>
  </Routes>;
}
