'use client';
import {useEffect,useRef,useState} from 'react';
import {api,upload,type Session} from '../lib/client';
import {mutate,plain} from './ScreenTools';

export default function UpgradeApplication({session,onUpgraded}:{session:Session;onUpgraded?:()=>void}){
 const [data,setData]=useState<any>(null),[error,setError]=useState(''),[status,setStatus]=useState(''),[busy,setBusy]=useState(false);
 const [requestedTier,setRequestedTier]=useState('POB Experienced Freelancer');
 const [fullName,setFullName]=useState('');
 const [email,setEmail]=useState('');
 const [notes,setNotes]=useState('');
 const [ethicsAgreed,setEthicsAgreed]=useState(false);
 const [termsAgreed,setTermsAgreed]=useState(false);
 const [signedId,setSignedId]=useState<number>(0);
 const [signedName,setSignedName]=useState('');
 const [extraIds,setExtraIds]=useState<{id:number;name:string}[]>([]);
 const [moreInfoNote,setMoreInfoNote]=useState('');
 const [showEthicsModal,setShowEthicsModal]=useState(false);
 const ethicsDialog=useRef<HTMLDialogElement>(null);

 async function load(){
  setError('');
  try{
   const out=await api('upgrade-application',session.nonce!);
   setData(out);
   setFullName(out.full_name||'');
   setEmail(out.account_email||'');
  }catch(e){setError((e as Error).message);}
 }

 useEffect(()=>{void load();},[session.nonce]);

 async function handleUpload(files:FileList|null,isSigned:boolean){
  if(!files?.length||!session.nonce)return;
  setBusy(true);setError('');
  try{
   for(const f of Array.from(files)){
    const up=await upload(f,session.nonce);
    if(isSigned){
     setSignedId(Number(up.id));
     setSignedName(up.title?.rendered||f.name);
     break;
    }else{
     setExtraIds(prev=>[...prev,{id:Number(up.id),name:up.title?.rendered||f.name}]);
    }
   }
  }catch(e){setError((e as Error).message);}
  finally{setBusy(false);}
 }

 async function submit(e:React.FormEvent){
  e.preventDefault();
  if(!session.nonce)return;
  setBusy(true);setError('');setStatus('');
  try{
   await mutate('poblancer/v1/upgrade-application',session,{
    action:'submit',
    full_name:fullName,
    account_email:email,
    requested_tier:requestedTier,
    work_ethics_agreed:ethicsAgreed,
    terms_agreed:termsAgreed,
    signed_agreement_attachment_id:signedId,
    supporting_attachment_ids:extraIds.map(x=>x.id),
    notes
   });
   setStatus('Your free upgrade application has been submitted for administrator review.');
   await load();
   onUpgraded?.();
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function submitMoreInfo(appId:number){
  if(!session.nonce)return;
  setBusy(true);setError('');setStatus('');
  try{
   await mutate('poblancer/v1/upgrade-application',session,{
    action:'reply_more_info',
    application_id:appId,
    notes:moreInfoNote,
    supporting_attachment_ids:extraIds.map(x=>x.id)
   });
   setMoreInfoNote('');
   setExtraIds([]);
   setStatus('Additional information submitted to the review team.');
   await load();
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 if(!data&&!error)return <section className="panel"><p role="status">Loading upgrade application…</p></section>;

 return <div style={{display:'grid',gap:'18px'}}>
  <section className="page-heading">
   <div>
    <span className="eyebrow">FREE TIER UPGRADE</span>
    <h1>Apply for POB Freelancer Collaboration Access</h1>
    <p>Upgrade for free from <strong>{data?.current_tier||'Independent / Rising Star Freelancer'}</strong> to access the POB Freelancer Support collaboration board.</p>
   </div>
  </section>

  {error&&<p className="alert" role="alert">{error}</p>}
  {status&&<p className="notice" role="status">{status}</p>}

  {data?.already_pob&&<section className="panel">
   <h2>Eligible POB Tier Active</h2>
   <p>Your account is already verified as <strong>{data.current_tier}</strong>. You have full access to <a href="#support">Project Support Collaboration</a>.</p>
  </section>}

  {data?.applications?.length>0&&<section className="panel">
   <h2>Application Status &amp; Review History</h2>
   <div style={{display:'grid',gap:'14px'}}>
    {data.applications.map((app:any)=><article key={app.id} style={{border:'1px solid var(--border,#e5e7eb)',borderRadius:'10px',padding:'14px'}}>
     <div style={{display:'flex',justifyContent:'space-between',gap:'10px',flexWrap:'wrap'}}>
      <strong>Requested Tier: {app.requested_tier}</strong>
      <span className="badge">{String(app.status).replaceAll('_',' ')}</span>
     </div>
     <p style={{margin:'6px 0'}}>Submitted on {new Date(app.created_at).toLocaleDateString()}. Note: Collaboration permissions are only granted after administrator approval.</p>
     {app.signed_file_url&&<p><a href={app.signed_file_url} target="_blank" rel="noopener noreferrer">View uploaded signed agreement letter ↗</a></p>}
     {app.admin_feedback&&<p className="notice" role="status"><strong>Administrator Feedback:</strong> {app.admin_feedback}</p>}
     {app.history?.length>0&&<details style={{marginTop:'8px'}}><summary>Full review timeline ({app.history.length})</summary><ul>{app.history.map((h:any)=><li key={h.id}><strong>{h.action.replaceAll('_',' ')}</strong> ({new Date(h.created_at).toLocaleString()}): {h.note}</li>)}</ul></details>}
     {app.status==='more_info_needed'&&<div style={{marginTop:'12px',paddingTop:'12px',borderTop:'1px solid #e5e7eb'}}>
      <h3>Respond to Administrator Request</h3>
      <textarea rows={3} value={moreInfoNote} onChange={e=>setMoreInfoNote(e.target.value)} placeholder="Provide the requested clarification or details..." style={{width:'100%',marginBottom:'8px'}}/>
      <label style={{display:'block',marginBottom:'8px'}}>Upload additional supporting documents (optional)<input type="file" multiple accept=".pdf,.doc,.docx,.png,.jpg,.jpeg" onChange={e=>void handleUpload(e.target.files,false)}/></label>
      <button type="button" className="button primary" disabled={busy} onClick={()=>void submitMoreInfo(app.id)}>{busy?'Submitting…':'Submit Additional Information'}</button>
     </div>}
    </article>)}
   </div>
  </section>}

  {data?.eligible&&!data?.applications?.some((a:any)=>['submitted','under_review'].includes(a.status))&&<section className="panel">
   <h2>Free Upgrade Application Form (₦0 Fee)</h2>
   <p>Submitting an application does not automatically unlock collaboration features. Our team reviews your signed agreement before updating your tier.</p>

   <div style={{background:'#f8fafc',border:'1px solid #e2e8f0',borderRadius:'10px',padding:'14px',margin:'12px 0'}}>
    <strong>Required Preparation Steps Before Submitting:</strong>
    <ol style={{margin:'8px 0 0 18px',display:'grid',gap:'6px'}}>
     <li>Read the <button type="button" className="text-button" style={{padding:0,textDecoration:'underline',fontWeight:600}} onClick={()=>{setShowEthicsModal(true);ethicsDialog.current?.showModal();}}>POB Work Ethics Rules (open popup)</button> or open the <a href={data.ethics_url||'/work-ethics'} target="_blank" rel="noopener noreferrer">Work Ethics Rules page ↗</a>.</li>
     <li>Visit the <a href={data.terms_url||'/terms'} target="_blank" rel="noopener noreferrer">Terms and Conditions page ↗</a>.</li>
     <li>Download the official Partnership Agreement PDF matching your requested category:
      <ul style={{marginTop:'4px'}}>
       {(data.target_tiers||[]).map((t:any)=><li key={t.value}><a href={t.pdf_url} download>{t.pdf_name} ↓</a></li>)}
      </ul>
     </li>
     <li>Sign the downloaded agreement letter and upload the signed file below.</li>
    </ol>
   </div>

   <form className="account-form" onSubmit={submit}>
    <fieldset disabled={busy} style={{display:'grid',gap:'12px'}}>
     <label>Full Name<input value={fullName} onChange={e=>setFullName(e.target.value)} required maxLength={200}/></label>
     <label>Freelancer Account Email<input type="email" value={email} onChange={e=>setEmail(e.target.value)} required/></label>
     <label>Current Freelancer Tier<input value={data.current_tier||''} readOnly/></label>
     <label>Requested Free Upgrade Tier
      <select value={requestedTier} onChange={e=>setRequestedTier(e.target.value)}>
       {(data.target_tiers||[]).map((t:any)=><option key={t.value} value={t.value}>{t.label}</option>)}
      </select>
     </label>
     <label>Upload Signed Agreement Letter (Required · PDF or Image)
      <input type="file" accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void handleUpload(e.target.files,true)}/>
      {signedId>0&&<small style={{color:'#166534',display:'block',marginTop:'4px'}}>Uploaded: {signedName} (Ready)</small>}
     </label>
     <label>Additional Supporting Documents (Optional)
      <input type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void handleUpload(e.target.files,false)}/>
      {extraIds.length>0&&<small style={{display:'block',marginTop:'4px'}}>{extraIds.map(x=>x.name).join(', ')}</small>}
     </label>
     <label>Additional Information for Reviewers (Optional)
      <textarea rows={4} value={notes} onChange={e=>setNotes(e.target.value)} placeholder="Share relevant experience, training batch, or portfolio notes..."/>
     </label>
     <label className="check"><input type="checkbox" checked={ethicsAgreed} onChange={e=>setEthicsAgreed(e.target.checked)} required/> I have read and agree to the POB Work Ethics Rules (including the 70/30 deadline and accountability rules).</label>
     <label className="check"><input type="checkbox" checked={termsAgreed} onChange={e=>setTermsAgreed(e.target.checked)} required/> I have visited the Terms and Conditions page, downloaded and signed the official agreement letter, and accept all Terms and Conditions.</label>
     <button type="submit" className="button primary" disabled={busy||!signedId||!ethicsAgreed||!termsAgreed}>{busy?'Submitting…':'Submit Free Upgrade Application'}</button>
    </fieldset>
   </form>
  </section>}

  <dialog ref={ethicsDialog} className="public-action-dialog" style={{maxWidth:'760px',width:'calc(100% - 24px)'}} onClose={()=>setShowEthicsModal(false)}>
   <button type="button" className="public-action-close" aria-label="Close Work Ethics Rules" onClick={()=>ethicsDialog.current?.close()}>×</button>
   {showEthicsModal&&data?.ethics_rules&&<div style={{maxHeight:'75vh',overflowY:'auto',paddingRight:'8px'}}>
    <h2>{data.ethics_rules.title}</h2>
    {(data.ethics_rules.sections||[]).map((s:any,i:number)=><div key={i} style={{marginBottom:'14px'}}>
     <h3>{s.heading}</h3>
     <ul>{(s.points||[]).map((pt:string,j:number)=><li key={j}>{pt}</li>)}</ul>
    </div>)}
    <button type="button" className="button primary" onClick={()=>{setEthicsAgreed(true);ethicsDialog.current?.close();}}>Acknowledge Rules &amp; Continue</button>
   </div>}
  </dialog>
 </div>;
}
