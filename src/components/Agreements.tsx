'use client';
import {useEffect,useState} from 'react';
import {api,upload,type Session} from '../lib/client';
import {mutate,plain} from './ScreenTools';

const money=(cents:number,cur='NGN')=>new Intl.NumberFormat('en-NG',{style:'currency',currency:cur||'NGN'}).format((cents||0)/100);

interface DraftMilestone{
 title:string;
 description:string;
 deliverables:string;
 acceptance_criteria:string;
 allocation_type:'fixed'|'percent';
 allocation_value:string;
 start_date:string;
 due_date:string;
 requires_payment_before_start:boolean;
}

const emptyMilestone=():DraftMilestone=>({
 title:'',
 description:'',
 deliverables:'',
 acceptance_criteria:'',
 allocation_type:'fixed',
 allocation_value:'',
 start_date:'',
 due_date:'',
 requires_payment_before_start:true
});

export default function Agreements({session,role,selectedId=0}:{session:Session;role:'employer'|'freelancer';selectedId?:number}){
 const [data,setData]=useState<any>(null),[gateways,setGateways]=useState<any[]>([]);
 const [activeId,setActiveId]=useState<number>(selectedId);
 const [detail,setDetail]=useState<any>(null),[splitsMeta,setSplitsMeta]=useState<any>(null);
 const [error,setError]=useState(''),[status,setStatus]=useState(''),[busy,setBusy]=useState(false);
 const [showCreate,setShowCreate]=useState(false);

 // Proposal builder form
 const [editAgId,setEditAgId]=useState<number>(0);
 const [employerUid,setEmployerUid]=useState('');
 const [title,setTitle]=useState('');
 const [scope,setScope]=useState('');
 const [totalAmount,setTotalAmount]=useState('');
 const [paymentMode,setPaymentMode]=useState<'milestone'|'full_upfront'>('milestone');
 const [upfrontPercent,setUpfrontPercent]=useState('0');
 const [startDate,setStartDate]=useState('');
 const [completionDate,setCompletionDate]=useState('');
 const [revisionTerms,setRevisionTerms]=useState('');
 const [additionalTerms,setAdditionalTerms]=useState('');
 const [draftMilestones,setDraftMilestones]=useState<DraftMilestone[]>([emptyMilestone()]);

 // Interaction inputs
 const [selectedGw,setSelectedGw]=useState('');
 const [actionNote,setActionNote]=useState('');
 const [amendSummary,setAmendSummary]=useState('');
 const [msNote,setMsNote]=useState<Record<number,string>>({});
 const [msFiles,setMsFiles]=useState<Record<number,number[]>>({});
 const [revNote,setRevNote]=useState<Record<number,string>>({});

 // Collaboration split invite
 const [collabUid,setCollabUid]=useState('');
 const [collabMsId,setCollabMsId]=useState('0');
 const [collabRole,setCollabRole]=useState('');
 const [collabResp,setCollabResp]=useState('');
 const [collabType,setCollabType]=useState<'percent'|'fixed'>('percent');
 const [collabVal,setCollabVal]=useState('');

 async function loadList(){
  setError('');
  try{
   const [out,payInfo]=await Promise.all([api('agreements',session.nonce!),api('agreements/pay',session.nonce!).catch(()=>({gateways:[]}))]);
   setData(out);
   const gws=payInfo?.gateways||[];
   setGateways(gws);
   if(gws.length&&!selectedGw)setSelectedGw(gws[0].id);
  }catch(e){setError((e as Error).message);}
 }

 async function loadDetail(id:number){
  if(!id)return;
  try{
   const [d,sp]=await Promise.all([api('agreements?id='+id,session.nonce!),api('agreements/splits?agreement_id='+id,session.nonce!).catch(()=>null)]);
   setDetail(d.agreement);
   setSplitsMeta(sp);
  }catch(e){setError((e as Error).message);}
 }

 useEffect(()=>{void loadList();},[session.nonce]);
 useEffect(()=>{if(selectedId>0)setActiveId(selectedId);},[selectedId]);
 useEffect(()=>{if(activeId>0)void loadDetail(activeId);else setDetail(null);},[activeId,session.nonce]);

 async function submitProposal(sendNow:boolean){
  if(!session.nonce)return;
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/agreements',session,{
    action:'save_proposal',
    agreement_id:editAgId||undefined,
    employer_user_id:Number(employerUid),
    title,
    scope,
    total_amount:Number(totalAmount),
    payment_mode:paymentMode,
    upfront_percent:Number(upfrontPercent||0),
    start_date:startDate,
    expected_completion_date:completionDate,
    revision_terms:revisionTerms,
    additional_terms:additionalTerms,
    send:sendNow,
    milestones:paymentMode==='full_upfront'?[]:draftMilestones.map(m=>({...m,allocation_value:Number(m.allocation_value||0)}))
   });
   setShowCreate(false);
   setEditAgId(0);
   setStatus(sendNow?'Custom project proposal sent to employer.':'Proposal draft saved.');
   await loadList();
   if(out?.agreement?.id)setActiveId(out.agreement.id);
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function agreementAction(action:string,extra:Record<string,unknown>={}){
  if(!session.nonce||!detail)return;
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/agreements',session,{action,agreement_id:detail.id,...extra});
   setDetail(out.agreement);
   setActionNote('');setAmendSummary('');
   setStatus('Updated project agreement cleanly.');
   await loadList();
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function startMilestonePayment(msId:number){
  if(!session.nonce||!detail)return;
  if(!selectedGw){setError('Please select a payment method.');return;}
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/agreements/pay',session,{
    action:'prepare_checkout',
    agreement_id:detail.id,
    milestone_id:msId,
    payment_method:selectedGw
   });
   if(out.gateway_id==='bacs'){
    setStatus('Bank transfer invoice Order #'+out.order_id+' created. Once transfer clears in WooCommerce, this milestone switches to Paid & Held.');
    await loadDetail(detail.id);
    return;
   }
   if(out.redirect){
    const u=new URL(out.redirect,session.home);
    if(u.protocol==='https:'||u.origin===new URL(session.home).origin){
     location.assign(u.href);
     return;
    }
   }
   await loadDetail(detail.id);
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function uploadMilestoneFiles(msId:number,files:FileList|null){
  if(!files?.length||!session.nonce)return;
  setBusy(true);setError('');
  try{
   const ids:number[]=[];
   for(const f of Array.from(files)){const up=await upload(f,session.nonce);ids.push(Number(up.id));}
   setMsFiles(prev=>({...prev,[msId]:[...(prev[msId]||[]),...ids]}));
  }catch(e){setError((e as Error).message);}
  finally{setBusy(false);}
 }

 async function inviteCollaborator(e:React.FormEvent){
  e.preventDefault();
  if(!session.nonce||!detail)return;
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/agreements/splits',session,{
    action:'invite',
    agreement_id:detail.id,
    collaborator_user_id:Number(collabUid),
    milestone_id:Number(collabMsId||0),
    role_title:collabRole,
    responsibilities:collabResp,
    share_type:collabType,
    share_value:Number(collabVal||0)
   });
   setDetail(out.agreement);
   setCollabUid('');setCollabRole('');setCollabResp('');setCollabVal('');
   setStatus('Collaboration invitation sent.');
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 async function respondSplit(splitId:number,decision:'accept'|'decline'|'change_requested'){
  if(!session.nonce||!detail)return;
  setBusy(true);setError('');setStatus('');
  try{
   const out=await mutate('poblancer/v1/agreements/splits',session,{action:'respond',agreement_id:detail.id,split_id:splitId,decision});
   setDetail(out.agreement);
   setStatus('Collaboration response saved.');
  }catch(err){setError(plain((err as Error).message));}
  finally{setBusy(false);}
 }

 return <div style={{display:'grid',gap:'18px'}}>
  <section className="page-heading">
   <div>
    <span className="eyebrow">CUSTOM PROJECTS &amp; MILESTONES</span>
    <h1>{role==='freelancer'?'Custom Project Proposals & Agreements':'Custom Project Agreements & Milestone Payments'}</h1>
    <p>{role==='freelancer'?'Draft tailored proposals with full upfront or milestone schedules, submit deliverables, and split work with collaborating freelancers.':'Review freelancer proposals, lock in formal project agreements, fund payments safely via WooCommerce, and approve deliverables.'}</p>
   </div>
   {role==='freelancer'&&<button type="button" className="button primary" onClick={()=>{setShowCreate(v=>!v);setActiveId(0);}}>{showCreate?'Close Builder':'+ New Custom Proposal'}</button>}
  </section>

  {error&&<p className="alert" role="alert">{error}</p>}
  {status&&<p className="notice" role="status">{status}</p>}

  {showCreate&&role==='freelancer'&&<section className="panel">
   <h2>{editAgId?'Revise Custom Project Proposal':'Create Custom Project Proposal'}</h2>
   <div className="account-form" style={{display:'grid',gap:'12px'}}>
    <label>Select Employer
     <select value={employerUid} onChange={e=>setEmployerUid(e.target.value)} required>
      <option value="">Choose an employer</option>
      {(data?.employers||[]).map((em:any)=><option key={em.user_id} value={em.user_id}>{em.name}</option>)}
     </select>
    </label>
    <label>Project Title<input value={title} onChange={e=>setTitle(e.target.value)} required placeholder="e.g. Full E-Commerce Redesign & Launch Campaign"/></label>
    <label>Project Scope &amp; Deliverables Description<textarea rows={4} value={scope} onChange={e=>setScope(e.target.value)} required placeholder="Define scope, included revisions, boundaries, and assumptions..."/></label>
    <div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(180px,1fr))',gap:'12px'}}>
     <label>Total Agreed Price (NGN)<input type="number" min="1" step="0.01" value={totalAmount} onChange={e=>setTotalAmount(e.target.value)} required/></label>
     <label>Payment Arrangement
      <select value={paymentMode} onChange={e=>setPaymentMode(e.target.value as 'milestone'|'full_upfront')}>
       <option value="milestone">Milestone / Instalment Payments</option>
       <option value="full_upfront">Full Payment Upfront (100%)</option>
      </select>
     </label>
     {paymentMode==='milestone'&&<label>Initial Upfront Deposit (%)<input type="number" min="0" max="95" step="0.5" value={upfrontPercent} onChange={e=>setUpfrontPercent(e.target.value)}/></label>}
     <label>Start Date<input type="date" value={startDate} onChange={e=>setStartDate(e.target.value)}/></label>
     <label>Expected Completion Date<input type="date" value={completionDate} onChange={e=>setCompletionDate(e.target.value)}/></label>
    </div>

    {paymentMode==='milestone'&&<div style={{border:'1px solid #e2e8f0',borderRadius:'10px',padding:'14px'}}>
     <div style={{display:'flex',justifyContent:'space-between',alignItems:'center',marginBottom:'10px'}}>
      <strong>Milestones Schedule</strong>
      <button type="button" className="button" onClick={()=>setDraftMilestones(prev=>[...prev,emptyMilestone()])}>+ Add Milestone</button>
     </div>
     {draftMilestones.map((ms,i)=><div key={i} style={{borderTop:i?'1px solid #e2e8f0':'none',paddingTop:i?'12px':0,marginTop:i?'12px':0,display:'grid',gap:'8px'}}>
      <div style={{display:'flex',justifyContent:'space-between',alignItems:'center'}}>
       <strong>Milestone #{i+1}</strong>
       {draftMilestones.length>1&&<button type="button" className="text-button" onClick={()=>setDraftMilestones(prev=>prev.filter((_,idx)=>idx!==i))}>Remove</button>}
      </div>
      <div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(160px,1fr))',gap:'8px'}}>
       <label>Milestone Title<input value={ms.title} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,title:e.target.value}:x))} required/></label>
       <label>Allocation Type
        <select value={ms.allocation_type} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,allocation_type:e.target.value as 'fixed'|'percent'}:x))}>
         <option value="fixed">Fixed Amount (NGN)</option>
         <option value="percent">Percentage (%)</option>
        </select>
       </label>
       <label>{ms.allocation_type==='percent'?'Percentage (%)':'Amount (NGN)'}<input type="number" min="0.01" step="0.01" value={ms.allocation_value} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,allocation_value:e.target.value}:x))} required/></label>
       <label>Start Date<input type="date" value={ms.start_date} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,start_date:e.target.value}:x))}/></label>
       <label>Due Date<input type="date" value={ms.due_date} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,due_date:e.target.value}:x))}/></label>
      </div>
      <label>Deliverables &amp; Acceptance Conditions<input value={ms.deliverables} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,deliverables:e.target.value}:x))} placeholder="Specific files or outputs required for employer approval"/></label>
      <label className="check"><input type="checkbox" checked={ms.requires_payment_before_start} onChange={e=>setDraftMilestones(prev=>prev.map((x,idx)=>idx===i?{...x,requires_payment_before_start:e.target.checked}:x))}/> Payment required before this milestone begins</label>
     </div>)}
    </div>}

    <label>Revision Terms (Optional)<textarea rows={2} value={revisionTerms} onChange={e=>setRevisionTerms(e.target.value)} placeholder="e.g. Up to 2 rounds of revisions included per milestone"/></label>
    <label>Additional Agreement Conditions (Optional)<textarea rows={2} value={additionalTerms} onChange={e=>setAdditionalTerms(e.target.value)}/></label>
    <div style={{display:'flex',gap:'10px',flexWrap:'wrap'}}>
     <button type="button" className="button" disabled={busy} onClick={()=>void submitProposal(false)}>Save Draft</button>
     <button type="button" className="button primary" disabled={busy} onClick={()=>void submitProposal(true)}>{busy?'Sending…':'Send Proposal to Employer'}</button>
    </div>
   </div>
  </section>}

  {detail?<>
   <section className="panel">
    <div style={{display:'flex',justifyContent:'space-between',gap:'10px',flexWrap:'wrap',alignItems:'center'}}>
     <div>
      <button type="button" className="text-button" onClick={()=>{setActiveId(0);location.hash='agreements';}}>← All Agreements</button>
      <h2 style={{marginTop:'4px'}}>{detail.ref_code} · {detail.title}</h2>
      <p>Employer: <strong>{detail.employer_name}</strong> · Lead Freelancer: <strong>{detail.lead_freelancer_name}</strong> · Revision {detail.proposal_revision}</p>
     </div>
     <div style={{display:'flex',gap:'8px',alignItems:'center'}}>
      {detail.frozen&&<span className="badge" style={{background:'#fee2e2',color:'#991b1b'}}>Dispute Hold Active</span>}
      <span className="badge">{String(detail.status).replaceAll('_',' ')}</span>
     </div>
    </div>

    <div className="stat-grid" style={{margin:'14px 0'}}>
     <article className="stat"><div><span>Agreed Total</span><strong>{money(detail.financials.proposal_cents,detail.currency)}</strong></div></article>
     <article className="stat"><div><span>Paid Verified</span><strong>{money(detail.financials.paid_cents,detail.currency)}</strong></div></article>
     <article className="stat"><div><span>Held Awaiting Release</span><strong>{money(detail.financials.held_cents,detail.currency)}</strong></div></article>
     <article className="stat"><div><span>Released Net</span><strong>{money(detail.financials.released_cents,detail.currency)}</strong></div></article>
     <article className="stat"><div><span>Outstanding Balance</span><strong>{money(detail.financials.outstanding_cents,detail.currency)}</strong></div></article>
     <article className="stat"><div><span>Platform Commission</span><strong>{money(detail.financials.platform_commission_cents,detail.currency)}</strong></div></article>
    </div>

    <p style={{fontSize:'13px',color:'#475569'}}>Payment Protection Note: Employer payments are verified server-side through WooCommerce orders and tracked in POBlancer’s internal platform holding ledger (awaiting milestone approval before release to freelancer balance). This is platform-managed milestone holding, not a third-party bank escrow.</p>

    <details open style={{marginTop:'10px'}}>
     <summary><strong>Scope &amp; Terms</strong></summary>
     <div style={{padding:'10px 0'}}>
      <p>{plain(detail.scope)}</p>
      {detail.revision_terms&&<p><strong>Revisions:</strong> {detail.revision_terms}</p>}
      {detail.additional_terms&&<p><strong>Additional Terms:</strong> {detail.additional_terms}</p>}
     </div>
    </details>

    {/* Proposal negotiation actions */}
    {detail.viewer_role==='employer'&&detail.status==='sent'&&<div style={{marginTop:'14px',paddingTop:'14px',borderTop:'1px solid #e2e8f0',display:'grid',gap:'10px'}}>
     <h3>Employer Proposal Review</h3>
     <textarea rows={2} value={actionNote} onChange={e=>setActionNote(e.target.value)} placeholder="Optional comment, change request details, or decline reason..."/>
     <div style={{display:'flex',gap:'10px',flexWrap:'wrap'}}>
      <button type="button" className="button primary" disabled={busy} onClick={()=>void agreementAction('accept_proposal')}>Accept Proposal &amp; Lock Agreement</button>
      <button type="button" className="button" disabled={busy} onClick={()=>void agreementAction('request_changes',{note:actionNote})}>Request Changes</button>
      <button type="button" className="button" disabled={busy} onClick={()=>void agreementAction('reject_proposal',{note:actionNote})}>Decline Proposal</button>
     </div>
    </div>}

    {detail.viewer_role==='lead_freelancer'&&['draft','changes_requested'].includes(detail.status)&&<div style={{marginTop:'12px',display:'flex',gap:'10px',flexWrap:'wrap'}}>
     <button type="button" className="button primary" disabled={busy} onClick={()=>void agreementAction('send_proposal')}>Send Proposal to Employer</button>
    </div>}

    {/* Mutual Amendment Flow */}
    {['accepted','active'].includes(detail.status)&&<div style={{marginTop:'14px',paddingTop:'14px',borderTop:'1px solid #e2e8f0'}}>
     {detail.pending_amendment?<div className="notice" role="status">
      <strong>Pending Amendment (Proposed by {detail.pending_amendment.proposed_by_role}):</strong> {detail.pending_amendment.summary}
      {detail.pending_amendment.proposed_by_user_id!==Number(session.user?.id)&&<div style={{marginTop:'8px'}}><button type="button" className="button primary" disabled={busy} onClick={()=>void agreementAction('approve_amendment')}>Approve Amendment (Dual Agreement)</button></div>}
     </div>:<details><summary>Propose Post-Acceptance Amendment (Requires Dual Approval)</summary>
      <div style={{display:'grid',gap:'8px',marginTop:'8px'}}>
       <input value={amendSummary} onChange={e=>setAmendSummary(e.target.value)} placeholder="Summary of timeline or scope amendment"/>
       <button type="button" className="button" disabled={busy||!amendSummary.trim()} onClick={()=>void agreementAction('propose_amendment',{summary:amendSummary})}>Submit Amendment Proposal</button>
      </div>
     </details>}
    </div>}
   </section>

   {/* Milestones & Payment Schedule */}
   <section className="panel">
    <div style={{display:'flex',justifyContent:'space-between',gap:'12px',flexWrap:'wrap',alignItems:'center'}}>
     <h2>Milestones &amp; Deliverables ({detail.milestones?.length||0})</h2>
     {detail.viewer_role==='employer'&&gateways.length>0&&<label style={{display:'flex',gap:'8px',alignItems:'center'}}>Payment Gateway:
      <select value={selectedGw} onChange={e=>setSelectedGw(e.target.value)}>
       {gateways.map((g:any)=><option key={g.id} value={g.id}>{g.title}{g.mode==='test'?' (Sandbox)':''}</option>)}
      </select>
     </label>}
    </div>

    <div style={{display:'grid',gap:'14px',marginTop:'12px'}}>
     {(detail.milestones||[]).map((m:any)=><article key={m.id} style={{border:'1px solid #e2e8f0',borderRadius:'10px',padding:'14px'}}>
      <div style={{display:'flex',justifyContent:'space-between',gap:'10px',flexWrap:'wrap'}}>
       <strong>{m.is_upfront?'Deposit · ':'Milestone '+m.seq+' · '}{m.title}</strong>
       <div style={{display:'flex',gap:'6px',alignItems:'center'}}>
        <span className="badge">{m.payment_state.replaceAll('_',' ')}</span>
        <span className="badge">{m.status.replaceAll('_',' ')}</span>
       </div>
      </div>
      <p style={{margin:'6px 0'}}>Amount: <strong>{money(m.amount_cents,detail.currency)}</strong>{m.employer_fee_cents>0&&` + Employer Fee ${money(m.employer_fee_cents,detail.currency)}`} · Freelancer Net: <strong>{money(m.net_entitlement_cents,detail.currency)}</strong>{m.due_date&&` · Due ${m.due_date}`}</p>
      {m.deliverables&&<p style={{fontSize:'13px'}}><strong>Deliverables:</strong> {m.deliverables}</p>}
      {m.submission_note&&<p className="notice"><strong>Submitted Work:</strong> {m.submission_note}</p>}
      {m.revision_note&&<p className="alert"><strong>Revision Requested:</strong> {m.revision_note}</p>}

      {detail.viewer_role==='employer'&&['accepted','active'].includes(detail.status)&&['unpaid','invoiced'].includes(m.payment_state)&&<div style={{marginTop:'10px'}}>
       <button type="button" className="button primary" disabled={busy} onClick={()=>void startMilestonePayment(m.id)}>Pay {money(m.amount_cents+m.employer_fee_cents,detail.currency)} via {gateways.find((g:any)=>g.id===selectedGw)?.title||'Checkout'}</button>
      </div>}

      {detail.viewer_role==='lead_freelancer'&&['accepted','active'].includes(detail.status)&&m.payment_state==='unpaid'&&!m.is_upfront&&<div style={{marginTop:'10px'}}>
       <button type="button" className="button" disabled={busy} onClick={()=>void agreementAction('request_next_payment',{milestone_id:m.id})}>Request Milestone Payment</button>
      </div>}

      {detail.viewer_role==='lead_freelancer'&&m.payment_state==='paid_held'&&['in_progress','revision_requested'].includes(m.status)&&<div style={{marginTop:'10px',display:'grid',gap:'8px'}}>
       <textarea rows={2} value={msNote[m.id]||''} onChange={e=>setMsNote(prev=>({...prev,[m.id]:e.target.value}))} placeholder="Describe completed deliverables or share repository/delivery links..."/>
       <div style={{display:'flex',gap:'10px',flexWrap:'wrap',alignItems:'center'}}>
        <input type="file" multiple accept=".pdf,.zip,.png,.jpg,.jpeg,.doc,.docx" onChange={e=>void uploadMilestoneFiles(m.id,e.target.files)}/>
        <button type="button" className="button primary" disabled={busy} onClick={()=>void agreementAction('submit_milestone',{milestone_id:m.id,note:msNote[m.id]||'',attachment_ids:msFiles[m.id]||[]})}>Submit Milestone Deliverable</button>
       </div>
      </div>}

      {detail.viewer_role==='employer'&&m.payment_state==='paid_held'&&m.status==='submitted'&&<div style={{marginTop:'10px',display:'grid',gap:'8px'}}>
       <input value={revNote[m.id]||''} onChange={e=>setRevNote(prev=>({...prev,[m.id]:e.target.value}))} placeholder="Revision feedback (required only if requesting revision)"/>
       <div style={{display:'flex',gap:'10px',flexWrap:'wrap'}}>
        <button type="button" className="button primary" disabled={busy||m.frozen} onClick={()=>void agreementAction('approve_milestone',{milestone_id:m.id})}>{m.frozen?'Locked by Active Dispute':'Approve Milestone & Release Funds'}</button>
        <button type="button" className="button" disabled={busy||!(revNote[m.id]||'').trim()} onClick={()=>void agreementAction('request_milestone_revision',{milestone_id:m.id,note:revNote[m.id]||''})}>Request Revision</button>
       </div>
      </div>}
     </article>)}
    </div>
   </section>

   {/* Project Team & Payment Splits */}
   <section className="panel">
    <h2>Collaborating Team &amp; Allocations ({detail.splits?.length||0})</h2>
    {detail.splits?.length>0?<div style={{display:'grid',gap:'10px',marginBottom:'12px'}}>
     {detail.splits.map((sp:any)=><div key={sp.id} style={{border:'1px solid #e2e8f0',borderRadius:'8px',padding:'10px',display:'flex',justifyContent:'space-between',gap:'10px',flexWrap:'wrap',alignItems:'center'}}>
      <div>
       <strong>{sp.collaborator_name}</strong> · {sp.role_title}
       {sp.responsibilities&&<div style={{fontSize:'13px'}}>{sp.responsibilities}</div>}
       {sp.share_type&&<div style={{fontSize:'13px'}}>Allocation: {sp.share_type==='fixed'?money(sp.fixed_cents,detail.currency):(sp.share_bps/100).toFixed(2)+'%'} · Payout: {sp.payout_status}</div>}
      </div>
      <div style={{display:'flex',gap:'8px',alignItems:'center'}}>
       <span className="badge">{sp.status.replaceAll('_',' ')}</span>
       {Number(sp.collaborator_user_id)===Number(session.user?.id)&&sp.status==='pending_acceptance'&&<>
        <button type="button" className="button primary" disabled={busy} onClick={()=>void respondSplit(sp.id,'accept')}>Accept Split</button>
        <button type="button" className="button" disabled={busy} onClick={()=>void respondSplit(sp.id,'decline')}>Decline</button>
       </>}
      </div>
     </div>)}
    </div>:<p>No additional collaborators assigned to this project.</p>}

    {detail.viewer_role==='lead_freelancer'&&splitsMeta?.freelancers?.length>0&&<form onSubmit={inviteCollaborator} style={{display:'grid',gap:'8px',marginTop:'10px',paddingTop:'10px',borderTop:'1px solid #e2e8f0'}}>
     <h3>Invite Collaborating Freelancer</h3>
     <div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(170px,1fr))',gap:'8px'}}>
      <label>Freelancer
       <select value={collabUid} onChange={e=>setCollabUid(e.target.value)} required>
        <option value="">Choose freelancer</option>
        {splitsMeta.freelancers.map((f:any)=><option key={f.user_id} value={f.user_id}>{f.name}</option>)}
       </select>
      </label>
      <label>Scope / Milestone
       <select value={collabMsId} onChange={e=>setCollabMsId(e.target.value)}>
        <option value="0">Entire Agreement</option>
        {(detail.milestones||[]).map((m:any)=><option key={m.id} value={m.id}>{m.title}</option>)}
       </select>
      </label>
      <label>Role Title<input value={collabRole} onChange={e=>setCollabRole(e.target.value)} required placeholder="e.g. Video Editor"/></label>
      <label>Share Type
       <select value={collabType} onChange={e=>setCollabType(e.target.value as 'percent'|'fixed')}>
        <option value="percent">Percentage (%)</option>
        <option value="fixed">Fixed Amount (NGN)</option>
       </select>
      </label>
      <label>Share Value<input type="number" min="0.01" step="0.01" value={collabVal} onChange={e=>setCollabVal(e.target.value)} required/></label>
     </div>
     <label>Responsibilities<input value={collabResp} onChange={e=>setCollabResp(e.target.value)} placeholder="Clear deliverables owned by collaborator"/></label>
     <button type="submit" className="button primary" disabled={busy}>Send Collaboration Terms</button>
    </form>}
   </section>

   {/* Audit Trail */}
   {detail.history?.length>0&&<section className="panel">
    <details><summary><strong>Agreement Audit History ({detail.history.length})</strong></summary>
     <ul style={{marginTop:'8px'}}>{detail.history.map((h:any)=><li key={h.id}><strong>{h.action.replaceAll('_',' ')}</strong> by {h.actor_name} ({h.actor_role}): {h.note} <small>({new Date(h.created_at).toLocaleString()})</small></li>)}</ul>
    </details>
   </section>}
  </>:!showCreate&&<section className="panel">
   <h2>Project Agreements ({data?.agreements?.length||0})</h2>
   {!data?.agreements?.length?<p>No custom project agreements yet.</p>:
   <div className="table-scroll"><table>
    <thead><tr><th>Reference</th><th>Title</th><th>Counterparty</th><th>Agreed Total</th><th>Held / Released</th><th>Status</th><th>Action</th></tr></thead>
    <tbody>
     {data.agreements.map((a:any)=><tr key={a.id}>
      <td><strong>{a.ref_code}</strong></td>
      <td>{a.title}</td>
      <td>{role==='employer'?a.lead_freelancer_name:a.employer_name}</td>
      <td>{money(a.financials.proposal_cents,a.currency)}</td>
      <td>{money(a.financials.held_cents,a.currency)} held / {money(a.financials.released_cents,a.currency)} released</td>
      <td><span className="badge">{String(a.status).replaceAll('_',' ')}</span></td>
      <td><button type="button" className="button" onClick={()=>{setActiveId(a.id);location.hash='agreements/'+a.id;}}>Open ↗</button></td>
     </tr>)}
    </tbody>
   </table></div>}
  </section>}
 </div>;
}
