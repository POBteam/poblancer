'use client';
import {useEffect,useState} from 'react';
import {api,upload,type Session} from '../lib/client';
import {mutate,plain} from './ScreenTools';

const money=(cents:number,cur='NGN')=>new Intl.NumberFormat('en-NG',{style:'currency',currency:cur}).format(cents/100);

export default function DisputesReports({session,mode='disputes'}:{session:Session;mode?:'disputes'|'reports'}){
 const [tab,setTab]=useState<'disputes'|'reports'>(mode);
 const [disputeData,setDisputeData]=useState<any>(null);
 const [reportData,setReportData]=useState<any>(null);
 const [error,setError]=useState('');
 const [status,setStatus]=useState('');
 const [busy,setBusy]=useState(false);

 // Dispute creation state
 const [ctxKey,setCtxKey]=useState('');
 const [dispCat,setDispCat]=useState('deliverable_quality');
 const [dispTitle,setDispTitle]=useState('');
 const [dispDesc,setDispDesc]=useState('');
 const [dispAmount,setDispAmount]=useState('');
 const [dispFiles,setDispFiles]=useState<number[]>([]);
 const [replyText,setReplyText]=useState<Record<number,string>>({});
 const [replyFiles,setReplyFiles]=useState<Record<number,number[]>>({});

 // Report creation state
 const [repTargetType,setRepTargetType]=useState('platform');
 const [repTargetId,setRepTargetId]=useState('');
 const [repCat,setRepCat]=useState('misconduct');
 const [repSubject,setRepSubject]=useState('');
 const [repDesc,setRepDesc]=useState('');
 const [repFiles,setRepFiles]=useState<number[]>([]);

 async function loadAll(){
  setError('');
  try{
   const [d,rp]=await Promise.all([api('disputes',session.nonce!),api('reports',session.nonce!)]);
   setDisputeData(d);
   setReportData(rp);
  }catch(e){setError((e as Error).message);}
 }

 useEffect(()=>{setTab(mode);},[mode]);
 useEffect(()=>{void loadAll();},[session.nonce]);

 async function uploadFiles(files:FileList|null,onDone:(ids:number[])=>void){
  if(!files?.length||!session.nonce)return;
  setBusy(true);setError('');
  try{
   const ids:number[]=[];
   for(const f of Array.from(files)){
    const up=await upload(f,session.nonce);
    ids.push(Number(up.id));
   }
   onDone(ids);
  }catch(e){setError((e as Error).message);}
  finally{setBusy(false);}
 }

 async function openDispute(e:React.FormEvent){
  e.preventDefault();
  if(!session.nonce)return;
  const [context_type,rawId]=ctxKey.split(':');
  const context_id=Number(rawId||0);
  if(!context_type||!context_id){setError('Please select a project or order.');return;}
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/disputes',session,{
    action:'open',
    context_type,
    context_id,
    category:dispCat,
    title:dispTitle,
    description:dispDesc,
    disputed_amount:Number(dispAmount||0),
    attachment_ids:dispFiles
   });
   setDispTitle('');setDispDesc('');setDispAmount('');setDispFiles([]);setCtxKey('');
   setStatus('Dispute '+out.ref_code+' opened. Held funds for this project remain locked pending review.');
   await loadAll();
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function replyDispute(disputeId:number){
  if(!session.nonce)return;
  setBusy(true);setError('');setStatus('');
  try{
   await mutate('poblancer/v1/disputes',session,{
    action:'reply',
    dispute_id:disputeId,
    message:replyText[disputeId]||'',
    attachment_ids:replyFiles[disputeId]||[]
   });
   setReplyText(prev=>({...prev,[disputeId]:''}));
   setReplyFiles(prev=>({...prev,[disputeId]:[]}));
   setStatus('Response added to dispute thread.');
   await loadAll();
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function submitReport(e:React.FormEvent){
  e.preventDefault();
  if(!session.nonce)return;
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/reports',session,{
    target_type:repTargetType,
    target_id:Number(repTargetId||0),
    category:repCat,
    subject:repSubject,
    description:repDesc,
    attachment_ids:repFiles
   });
   setRepTargetId('');setRepSubject('');setRepDesc('');setRepFiles([]);
   setStatus('Report '+out.ref_code+' submitted for administrator review.');
   await loadAll();
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 return <div style={{display:'grid',gap:'18px'}}>
  <section className="page-heading">
   <div>
    <span className="eyebrow">TRUST &amp; RESOLUTION</span>
    <h1>{tab==='disputes'?'Project Disputes & Resolution':'Report Misconduct or Platform Concerns'}</h1>
    <p>{tab==='disputes'?'Open and manage disputes across custom projects, milestones, services, and proposals. Disputed funds cannot be released while under review.':'Report inappropriate behavior, suspicious activity, abuse, or platform concerns separately from project disputes.'}</p>
   </div>
   <div style={{display:'flex',gap:'8px',flexWrap:'wrap'}}>
    <button type="button" className={'button '+(tab==='disputes'?'primary':'')} onClick={()=>{setTab('disputes');location.hash='disputes';}}>Project Disputes</button>
    <button type="button" className={'button '+(tab==='reports'?'primary':'')} onClick={()=>{setTab('reports');location.hash='reports';}}>Report Issue</button>
   </div>
  </section>

  {error&&<p className="alert" role="alert">{error}</p>}
  {status&&<p className="notice" role="status">{status}</p>}

  {tab==='disputes'&&<>
   <section className="panel">
    <h2>Open a Project or Payment Dispute</h2>
    <p>Available to all account types (Employers, Rising Stars, Independent Freelancers, and POB Freelancers).</p>
    {!disputeData?.contexts?.length?<p>No active or completed projects, agreements, or orders found yet.</p>:
    <form className="account-form" onSubmit={openDispute}>
     <fieldset disabled={busy} style={{display:'grid',gap:'10px'}}>
      <label>Project / Order / Agreement
       <select value={ctxKey} onChange={e=>setCtxKey(e.target.value)} required>
        <option value="">Select project or order</option>
        {disputeData.contexts.map((c:any)=><option key={c.context_type+':'+c.context_id} value={c.context_type+':'+c.context_id}>{c.label}</option>)}
       </select>
      </label>
      <label>Dispute Category
       <select value={dispCat} onChange={e=>setDispCat(e.target.value)}>
        <option value="non_payment">Non-payment or Funding Delay</option>
        <option value="non_delivery">Non-delivery / Missed Deadline</option>
        <option value="deliverable_quality">Milestone Quality or Completeness</option>
        <option value="unfair_rejection">Unfair Milestone Rejection</option>
        <option value="scope_disagreement">Scope or Milestone Conditions Disagreement</option>
        <option value="payment_release">Payment Release Disagreement</option>
        <option value="collaboration_split">Collaboration Payment Split Disagreement</option>
       </select>
      </label>
      <label>Dispute Title<input value={dispTitle} onChange={e=>setDispTitle(e.target.value)} required maxLength={200} placeholder="Brief summary of the dispute"/></label>
      <label>Amount in Dispute (NGN, optional)<input type="number" min="0" step="0.01" value={dispAmount} onChange={e=>setDispAmount(e.target.value)}/></label>
      <label>Detailed Description &amp; Evidence Summary<textarea rows={4} value={dispDesc} onChange={e=>setDispDesc(e.target.value)} required placeholder="Describe the issue clearly, referencing milestone numbers, deliverables, or messages..."/></label>
      <label>Supporting Evidence Files (Optional · PDF/Images/Docs)<input type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void uploadFiles(e.target.files,ids=>setDispFiles(prev=>[...prev,...ids]))}/>{dispFiles.length>0&&<small>{dispFiles.length} evidence file(s) attached</small>}</label>
      <button type="submit" className="button primary" disabled={busy}>{busy?'Submitting…':'Submit Dispute'}</button>
     </fieldset>
    </form>}
   </section>

   <section className="panel">
    <h2>Your Disputes ({disputeData?.disputes?.length||0})</h2>
    {!disputeData?.disputes?.length?<p>No disputes filed on your account.</p>:
    <div style={{display:'grid',gap:'16px'}}>
     {disputeData.disputes.map((d:any)=><article key={d.id} style={{border:'1px solid #e2e8f0',borderRadius:'10px',padding:'16px'}}>
      <div style={{display:'flex',justifyContent:'space-between',gap:'10px',flexWrap:'wrap'}}>
       <div><strong>{d.ref_code}</strong> · {d.title}</div>
       <div style={{display:'flex',gap:'6px',alignItems:'center'}}>
        {d.hold_active&&<span className="badge" style={{background:'#fee2e2',color:'#991b1b'}}>Payout Locked</span>}
        <span className="badge">{String(d.status).replaceAll('_',' ')}</span>
       </div>
      </div>
      <p style={{margin:'6px 0',fontSize:'13px'}}>Category: {d.category.replaceAll('_',' ')} · Parties: {d.opened_by_name} vs {d.respondent_name}{d.disputed_cents>0&&` · Amount: ${money(d.disputed_cents)}`}</p>
      {d.resolution_note&&<p className="notice" role="status"><strong>Resolution ({d.resolution_outcome.replaceAll('_',' ')}):</strong> {d.resolution_note}</p>}
      <div style={{display:'grid',gap:'8px',margin:'10px 0'}}>
       {(d.messages||[]).map((m:any)=><div key={m.id} style={{background:m.sender_role==='admin'?'#eff6ff':'#f8fafc',padding:'10px',borderRadius:'8px'}}>
        <strong>{m.sender_name} ({m.sender_role})</strong> <small>{new Date(m.created_at).toLocaleString()}</small>
        <p style={{margin:'4px 0 0'}}>{plain(m.message)}</p>
        {m.attachments?.length>0&&<p style={{margin:'4px 0 0'}}>{m.attachments.map((a:any)=><a key={a.id} href={a.url} target="_blank" rel="noopener noreferrer" style={{marginRight:'10px'}}>Attachment: {a.name} ↗</a>)}</p>}
       </div>)}
      </div>
      {!['resolved','closed'].includes(d.status)&&<div style={{display:'grid',gap:'8px',marginTop:'10px'}}>
       <textarea rows={2} value={replyText[d.id]||''} onChange={e=>setReplyText(prev=>({...prev,[d.id]:e.target.value}))} placeholder="Post a response or additional evidence explanation..."/>
       <div style={{display:'flex',gap:'10px',flexWrap:'wrap',alignItems:'center'}}>
        <input type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void uploadFiles(e.target.files,ids=>setReplyFiles(prev=>({...prev,[d.id]:[...(prev[d.id]||[]),...ids]})))}/>
        <button type="button" className="button primary" disabled={busy} onClick={()=>void replyDispute(d.id)}>Send Response / Evidence</button>
       </div>
      </div>}
     </article>)}
    </div>}
   </section>
  </>}

  {tab==='reports'&&<>
   <section className="panel">
    <h2>Report Misconduct or Platform Abuse</h2>
    <p>Separate from contractual project disputes. Reports are reviewed confidentially by administrators.</p>
    <form className="account-form" onSubmit={submitReport}>
     <fieldset disabled={busy} style={{display:'grid',gap:'10px'}}>
      <label>Target Type
       <select value={repTargetType} onChange={e=>setRepTargetType(e.target.value)}>
        <option value="platform">General Platform Concern</option>
        <option value="freelancer">Freelancer Profile</option>
        <option value="employer">Employer Profile</option>
        <option value="service">Service Listing</option>
        <option value="project">Project Listing</option>
        <option value="job_listing">Job Listing</option>
        <option value="agreement">Custom Project Agreement</option>
       </select>
      </label>
      <label>Listing or Reference ID (Optional)<input type="number" min="0" value={repTargetId} onChange={e=>setRepTargetId(e.target.value)} placeholder="Optional ID"/></label>
      <label>Report Category
       <select value={repCat} onChange={e=>setRepCat(e.target.value)}>
        <option value="misconduct">Misconduct or Harassment</option>
        <option value="suspicious_activity">Suspicious or Fraudulent Activity</option>
        <option value="off_platform">Off-Platform Contact / Circumvention</option>
        <option value="abuse">Spam or Abuse</option>
        <option value="other">Other Concern</option>
       </select>
      </label>
      <label>Subject<input value={repSubject} onChange={e=>setRepSubject(e.target.value)} required maxLength={200}/></label>
      <label>Description<textarea rows={4} value={repDesc} onChange={e=>setRepDesc(e.target.value)} required placeholder="Provide details, dates, and context..."/></label>
      <label>Evidence / Screenshots (Optional)<input type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void uploadFiles(e.target.files,ids=>setRepFiles(prev=>[...prev,...ids]))}/>{repFiles.length>0&&<small>{repFiles.length} file(s) attached</small>}</label>
      <button type="submit" className="button primary" disabled={busy}>{busy?'Submitting…':'Submit Report'}</button>
     </fieldset>
    </form>
   </section>

   <section className="panel">
    <h2>Your Submitted Reports ({reportData?.reports?.length||0})</h2>
    {!reportData?.reports?.length?<p>No reports submitted.</p>:
    <div style={{display:'grid',gap:'12px'}}>
     {reportData.reports.map((rp:any)=><article key={rp.id} style={{border:'1px solid #e2e8f0',borderRadius:'10px',padding:'14px'}}>
      <div style={{display:'flex',justifyContent:'space-between',gap:'10px',flexWrap:'wrap'}}>
       <strong>{rp.ref_code} · {rp.subject}</strong>
       <span className="badge">{String(rp.status).replaceAll('_',' ')}</span>
      </div>
      <p style={{margin:'6px 0'}}>{rp.description}</p>
      {rp.admin_reply&&<p className="notice" role="status"><strong>Administrator Reply:</strong> {rp.admin_reply}</p>}
     </article>)}
    </div>}
   </section>
  </>}
 </div>;
}
