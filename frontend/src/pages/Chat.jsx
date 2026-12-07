import { useEffect, useRef, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { MPage, Page } from '../app/Layout';
import { fileUrl, get, post, upload } from '../app/api';
import { useAuth } from '../app/auth';
import { Avatar, Empty, Modal, Spinner, useToast } from '../app/ui';
import { fdt } from '../app/util';
import { packFile } from './Tasks';

const ago = (s) => { if (!s) return ''; const d = (Date.now() - new Date(s.replace(' ', 'T'))) / 60000; return d < 1 ? 'now' : d < 60 ? Math.round(d) + 'm' : d < 1440 ? Math.round(d / 60) + 'h' : Math.round(d / 1440) + 'd'; };
const isImg = (p) => /\.(jpe?g|png|webp)$/i.test(p || '');

/** Messages of one conversation with a composer; polls for new messages every 4 s. */
export function Conversation({ ch, compact, onSeen }) {
  const [d, setD] = useState(null); const [txt, setTxt] = useState(''); const [busy, setBusy] = useState(false);
  const toast = useToast(); const end = useRef(); const fileRef = useRef(); const last = useRef(0);
  useEffect(() => {
    let alive = true; setD(null); last.current = 0;
    const load = async () => {
      try {
        const r = await get('chat/msgs', { ch, after: last.current || undefined }); if (!alive) return;
        if (r.items.length || !last.current) { setD((x) => (x && last.current ? { ...r, items: [...x.items, ...r.items] } : r)); if (r.items.length) { last.current = r.items[r.items.length - 1].id; onSeen?.(); } }
      } catch (e) { if (alive && !last.current) setD({ error: e.message }); }
    };
    load(); const t = setInterval(() => { if (!document.hidden) load(); }, 4000);
    return () => { alive = false; clearInterval(t); };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ch]);
  useEffect(() => { end.current?.scrollIntoView({ block: 'end' }); }, [d?.items?.length]);
  const send = async (files) => {
    if (busy || (!txt.trim() && !files?.length)) return; setBusy(true);
    const fd = new FormData(); fd.append('ch', ch); fd.append('body', files?.length ? '' : txt);
    for (const f of files || []) fd.append('files[]', await packFile(f));
    try { await upload('chat/send', fd); if (!files?.length) setTxt('');
      const r = await get('chat/msgs', { ch, after: last.current }); if (r.items.length) { last.current = r.items[r.items.length - 1].id; setD((x) => ({ ...x, items: [...x.items, ...r.items] })); }
    } catch (e) { toast(e.message, 'err'); }
    setBusy(false);
  };
  if (!d) return <Spinner />; if (d.error) return <div className="flash f-err">{d.error}</div>;
  let prevDay = '';
  return <div className={'conv' + (compact ? ' compact' : '')}>
    {!compact && <div className="conv-h"><b>{d.channel.title}</b><small>{d.channel.kind === 'channel' ? (d.channel.audience === 'field' ? 'Inspectors + QC managers' : 'Whole internal team') : d.channel.members.join(', ')}</small></div>}
    <div className="msgs">{!d.items.length && <Empty>No messages yet — say hello 👋</Empty>}
      {d.items.map((m) => { const day = m.created_at.slice(0, 10); const sep = day !== prevDay; prevDay = day; const mine = +m.user_id === +d.me;
        return <div key={m.id}>{sep && <p className="cday"><span>{new Date(day + 'T00:00').toLocaleDateString('en-IN', { weekday: 'short', day: '2-digit', month: 'short' })}</span></p>}
          <div className={'msg' + (mine ? ' mine' : '')}>{!mine && <Avatar name={m.name || '?'} size={26} />}<div className="bub">{!mine && <b>{m.name}</b>}
            {m.body && <p>{m.body}</p>}{m.file_path && (isImg(m.file_path) ? <a href={fileUrl(m.file_path)} target="_blank" rel="noreferrer"><img src={fileUrl(m.file_path)} alt="" /></a> : <a className="cm-file" href={fileUrl(m.file_path, 1)}>📎 {m.file_name}</a>)}
            <small>{fdt(m.created_at).split(' · ')[1]}</small></div></div></div>; })}<div ref={end} /></div>
    <form className="cbox" onSubmit={(e) => { e.preventDefault(); send(); }}>
      <input type="file" ref={fileRef} multiple hidden accept="image/*,.pdf,.xlsx,.xls,.csv,.doc,.docx" onChange={(e) => { send([...e.target.files]); e.target.value = ''; }} />
      <button type="button" className="btn sm ghost" title="Photo / file" onClick={() => fileRef.current.click()}>📎</button>
      <input type="text" value={txt} onChange={(e) => setTxt(e.target.value)} placeholder="Type a message…" /><button className="btn pri sm" disabled={busy}>Send</button></form>
  </div>;
}

function NewChat({ people, onDone }) {
  const [sel, setSel] = useState([]); const [name, setName] = useState(''); const [qs, setQs] = useState(''); const toast = useToast();
  const go = async () => { try { const r = await post('chat/start', { users: sel, name }); onDone(r.id); } catch (e) { toast(e.message, 'err'); } };
  return <div><input type="text" placeholder="Search people…" value={qs} onChange={(e) => setQs(e.target.value)} style={{ marginBottom: 8 }} />
    <div className="pick">{people.filter((p) => p.name.toLowerCase().includes(qs.toLowerCase())).map((p) => <label key={p.id} className={sel.includes(p.id) ? 'on' : ''}>
      <input type="checkbox" checked={sel.includes(p.id)} onChange={() => setSel((s) => (s.includes(p.id) ? s.filter((x) => x !== p.id) : [...s, p.id]))} /><Avatar name={p.name} size={24} /> {p.name} <small>{p.designation || p.role.replace('_', ' ')}</small></label>)}</div>
    {sel.length > 1 && <div className="f" style={{ marginTop: 10 }}><label>Group name</label><input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Jaipur cluster" /></div>}
    <div className="row-end" style={{ marginTop: 10 }}><button className="btn pri" disabled={!sel.length} onClick={go}>{sel.length > 1 ? `Create group (${sel.length + 1})` : 'Open chat'}</button></div></div>;
}

function ChatList({ list, cur, onOpen, onNew }) {
  return <div className="clist"><div className="clist-h"><b>Conversations</b><button className="btn sm pri" onClick={onNew}>+ New</button></div>
    {list.map((c) => <a key={c.id} href="#" className={(+cur === c.id ? 'on ' : '') + (c.unread ? 'un' : '')} onClick={(e) => { e.preventDefault(); onOpen(c.id); }}>
      <span className={'cic k-' + c.kind}>{c.kind === 'channel' ? '#' : c.kind === 'job' ? '📋' : c.kind === 'group' ? '👥' : <Avatar name={c.title} size={30} />}</span>
      <div><b>{c.kind === 'channel' ? c.title.slice(2) : c.title}</b><small>{c.last || 'No messages yet'}</small></div>
      <span className="cmeta"><small>{ago(c.last_at)}</small>{c.unread ? <i>{c.unread}</i> : null}</span></a>)}</div>;
}
function useChatList() {
  const [d, setD] = useState(null);
  const load = async () => { try { setD(await get('chat/list')); } catch { /* offline */ } };
  useEffect(() => { load(); const t = setInterval(() => { if (!document.hidden) load(); }, 12000); return () => clearInterval(t); }, []);
  return [d, load];
}

/** Desktop Team Chat: conversation list + open conversation. */
export default function Chat() {
  const { id } = useParams(); const nav = useNavigate(); const [d, load] = useChatList(); const [nw, setNw] = useState(false); const { refresh } = useAuth();
  const cur = id || d?.channels[0]?.id;
  return <Page title="Team Chat" sub="Channels, direct and group messages — photos and files too">
    {!d ? <Spinner /> : <div className="chat">
      <ChatList list={d.channels} cur={cur} onOpen={(c) => nav('/chat/' + c)} onNew={() => setNw(true)} />
      <div className="cpane">{cur ? <Conversation key={cur} ch={cur} onSeen={() => { load(); refresh(); }} /> : <Empty>Pick a conversation.</Empty>}</div></div>}
    <Modal open={nw} title="New message" onClose={() => setNw(false)}>{nw && d && <NewChat people={d.people} onDone={(c) => { setNw(false); load(); nav('/chat/' + c); }} />}</Modal>
  </Page>;
}

/** Inspector app chat: list → conversation. */
export function AppChat() {
  const { id } = useParams(); const nav = useNavigate(); const [d, load] = useChatList(); const [nw, setNw] = useState(false); const { refresh } = useAuth();
  if (id) { const c = d?.channels.find((x) => +x.id === +id); return <MPage title={c ? c.title : 'Chat'} back="/app/chat"><div className="mchat"><Conversation ch={id} compact onSeen={() => { load(); refresh(); }} /></div></MPage>; }
  return <MPage title="Team Chat" right={<button className="mbtn-s" onClick={() => setNw(true)}>+ New</button>}>
    {!d ? <Spinner /> : <div className="mcard" style={{ padding: 0 }}><ChatList list={d.channels} onOpen={(c) => nav('/app/chat/' + c)} onNew={() => setNw(true)} /></div>}
    {nw && d && <div className="msheet"><div className="msheet-b"><div className="dh"><b>New message</b><button className="btn sm" onClick={() => setNw(false)}>✕</button></div><NewChat people={d.people} onDone={(c) => { setNw(false); load(); nav('/app/chat/' + c); }} /></div></div>}
  </MPage>;
}

/** Comment thread inside a QC job (desktop job view and inspector job screen). */
export function JobThread({ jobId, compact }) {
  const [ch, setCh] = useState(null); const [err, setErr] = useState(null);
  useEffect(() => { get('chat/job', { job: jobId }).then((r) => setCh(r.id)).catch((e) => setErr(e.message)); }, [jobId]);
  if (err) return null;
  return <div className="jthread">{ch ? <Conversation ch={ch} compact /> : <Spinner />}</div>;
}
