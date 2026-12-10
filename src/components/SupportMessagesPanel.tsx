'use client';
import {useEffect,useState} from 'react';
import {api,upload,type Session} from '@/lib/client';
import {mutate,plain} from './ScreenTools';

export default function SupportMessagesPanel({session,cases}:{session:Session;cases:any[]}){
 const [rows,setRows]=useState<any[]>([]),[caseId,setCaseId]=useState('0'),[entryType,setEntryType]=useState<'feedback'|'complaint'|'dispute'|'evidence'>('feedback');
 const [message,setMessage]=useState(''),[files,setFiles]=useState<number[]>([]),[busy,setBusy]=useState(false),[err,setErr]=useState(''),[ok,setOk]=useState('');

 async function load(){
  if(!session.nonce)return;
  try{
   const out=await api('support/messages',session.nonce);
   setRows(out?.messages||[]);
  }catch{}
 }

 useEffect(()=>{void load();},[session.nonce]);

 async function handleFiles(list:FileList|null){
  if(!list?.length||!session.nonce)return;
  setBusy(true);setErr('');
  try{
   const ids:number[]=[];
   for(const f of Array.from(list)){const u=await upload(f,session.nonce);ids.push(Number(u.id));}
   setFiles(prev=>[...prev,...ids]);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function submit(e:React.FormEvent){
  e.preventDefault();
  if(!session.nonce)return;
  setBusy(true);setErr('');setOk('');
  try{
   await mutate('poblancer/v1/support/messages',session,{
    case_id:Number(caseId||0),
    entry_type:entryType,
    message,
    attachment_ids:files
   });
   setMessage('');setFiles([]);
   setOk('Submitted to POBlancer Support administration.');
   await load();
  }catch(e){setErr(plain((e as Error).message));}
  finally{setBusy(false);}
 }

 return <section className="panel" style={{marginTop:'18px'}}>
  <h2>Support Disputes, Feedback &amp; Administrator Replies</h2>
  <p className="fine">Submit complaints, explanations, collaboration dispute evidence, or feedback. Administrator replies from POBlancer appear directly below.</p>
  {err&&<p className="alert" role="alert">{err}</p>}
  {ok&&<p className="notice" role="status">{ok}</p>}
  <form onSubmit={submit} style={{display:'grid',gap:'10px',marginBottom:'14px'}}>
   <div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(180px,1fr))',gap:'10px'}}>
    <label>Related Assignment / Case
     <select value={caseId} onChange={e=>setCaseId(e.target.value)}>
      <option value="0">General Support / Collaboration</option>
      {cases.map((c:any)=><option key={c.id} value={c.id}>Assignment #{c.source_id}: {c.title}</option>)}
     </select>
    </label>
    <label>Entry Type
     <select value={entryType} onChange={e=>setEntryType(e.target.value as any)}>
      <option value="feedback">Feedback / Explanation</option>
      <option value="complaint">Complaint</option>
      <option value="dispute">Collaboration / Share Dispute</option>
      <option value="evidence">Supporting Evidence</option>
     </select>
    </label>
   </div>
   <label>Message or Explanation<textarea rows={3} value={message} onChange={e=>setMessage(e.target.value)} required placeholder="Share your feedback, dispute details, or reply to an administrator message..."/></label>
   <div style={{display:'flex',gap:'10px',flexWrap:'wrap',alignItems:'center'}}>
    <input type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void handleFiles(e.target.files)}/>
    <button type="submit" className="button primary" disabled={busy}>{busy?'Sending…':'Submit Support Entry'}</button>
   </div>
  </form>
  {rows.length>0?<div style={{display:'grid',gap:'8px'}}>
   {rows.map((r:any)=><div key={r.id} style={{background:r.sender_role==='admin'?'#eff6ff':'#f8fafc',padding:'10px',borderRadius:'8px'}}>
    <strong>{r.sender_name} ({r.sender_role==='admin'?'Administrator':r.entry_type})</strong> · <small>{new Date(r.created_at).toLocaleString()}</small>
    <p style={{margin:'4px 0 0'}}>{plain(r.message)}</p>
    {r.attachments?.length>0&&<p style={{margin:'4px 0 0'}}>{r.attachments.map((a:any)=><a key={a.id} href={a.url} target="_blank" rel="noopener noreferrer" style={{marginRight:'8px'}}>Evidence: {a.name} ↗</a>)}</p>}
   </div>)}
  </div>:<p className="fine">No support messages or administrator replies yet.</p>}
 </section>;
}
