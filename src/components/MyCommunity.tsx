'use client';
import {useCallback,useEffect,useState} from 'react';
import {api,type Session} from '../lib/client';
import {mutate} from './ScreenTools';

export default function MyCommunity({session}:{session:Session}){
 const [data,setData]=useState<any>(null),[err,setErr]=useState(''),[msg,setMsg]=useState(''),[busy,setBusy]=useState(false);
 const [tab,setTab]=useState<'affiliations'|'members'|'invite'|'csv'|'propose'|'sent'|'qa'>('affiliations');
 const [commId,setCommId]=useState<number>(0);

 // Single invite state
 const [stuName,setStuName]=useState(''),[stuEmail,setStuEmail]=useState(''),[stuProg,setStuProg]=useState(''),[stuConfirmed,setStuConfirmed]=useState(true),[lastInvite,setLastInvite]=useState<any>(null);

 // Bulk CSV state
 const [csvText,setCsvText]=useState(''),[csvPreview,setCsvPreview]=useState<any[]|null>(null),[csvConfirmed,setCsvConfirmed]=useState(true),[csvResults,setCsvResults]=useState<any[]|null>(null);

 // Existing freelancer search state
 const [searchQ,setSearchQ]=useState(''),[searchResults,setSearchResults]=useState<any[]>([]),[searchDone,setSearchDone]=useState(false);

 const load=useCallback(async(selectedCid=commId)=>{
  if(!session?.nonce)return;
  try{
   const q=selectedCid>0?'?community_id='+selectedCid:'';
   const out=await api('community/my'+q,session.nonce);
   setData(out);
   if(out?.active_community?.id){
    setCommId(out.active_community.id);
    if(tab==='affiliations'&&(!out.affiliations||!out.affiliations.some((a:any)=>a.consent_status==='pending_freelancer'))){
     setTab('members');
    }
   }
  }catch(e){setErr((e as Error).message);}
 },[session?.nonce,commId]);

 useEffect(()=>{load();},[session?.nonce]);

 async function respondConsent(badgeId:number,accept:boolean){
  setBusy(true);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/community/membership',session,{action:'respond_consent',badge_id:badgeId,accept});
   setMsg(out?.message||'Membership response saved.');
   await load();
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function sendSingleInvite(e:React.FormEvent){
  e.preventDefault();
  if(!commId)return;
  setBusy(true);setErr('');setMsg('');setLastInvite(null);
  try{
   const out=await mutate('poblancer/v1/community/invitations',session,{
    action:'create_invite',
    community_id:commId,
    student_name:stuName,
    student_email:stuEmail,
    training_program:stuProg,
    training_confirmed:stuConfirmed,
   });
   setMsg(out?.message||'Student invitation generated.');
   if(out?.invite)setLastInvite(out.invite);
   setStuName('');setStuEmail('');setStuProg('');
   await load(commId);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function sendInviteEmail(invitationId:number,inviteUrl?:string){
  if(!commId||!invitationId)return;
  setBusy(true);setErr('');setMsg('');
  try{
   let rawToken='';
   if(inviteUrl){
    try{rawToken=new URL(inviteUrl).searchParams.get('invite')||'';}catch{}
   }
   const out=await mutate('poblancer/v1/community/invitations',session,{
    action:'send_invite_email',
    community_id:commId,
    invitation_id:invitationId,
    raw_token:rawToken,
   });
   setMsg(out?.message||'Invitation email sent.');
   if(lastInvite&&Number(lastInvite.id)===invitationId){
    setLastInvite({...lastInvite,emailed_to:out?.emailed?.emailed_to||lastInvite.student_email,invite_url:out?.emailed?.invite_url||lastInvite.invite_url});
   }
   await load(commId);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 function downloadBulkLinksCsv(){
  if(!csvResults||!csvResults.length)return;
  const esc=(v:unknown)=>'"'+String(v??'').replace(/"/g,'""')+'"';
  const header=['Student Name','Student Email','Training Program','Proposed Category','Expires At (UTC)','Registration Link'];
  const lines=[header.map(esc).join(',')];
  for(const row of csvResults){
   const tier=row.training_confirmed?'POB Internally Trained Freelancer':'Selected at Registration';
   lines.push([row.student_name,row.student_email,row.training_program||'',tier,row.expires_at||'',row.invite_url||''].map(esc).join(','));
  }
  const blob=new Blob([lines.join('\r\n')],{type:'text/csv;charset=utf-8;'});
  const url=URL.createObjectURL(blob);
  const a=document.createElement('a');
  a.href=url;
  a.download='community-student-invitations.csv';
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  URL.revokeObjectURL(url);
 }

 async function previewCsv(){
  if(!commId||!csvText.trim())return;
  setBusy(true);setErr('');setMsg('');setCsvResults(null);
  try{
   const out=await mutate('poblancer/v1/community/invitations',session,{action:'preview_csv',community_id:commId,csv:csvText});
   setCsvPreview(Array.isArray(out?.rows)?out.rows:[]);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function processCsv(){
  if(!commId||!csvText.trim())return;
  setBusy(true);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/community/invitations',session,{action:'send_csv',community_id:commId,csv:csvText,training_confirmed:csvConfirmed});
   setMsg(out?.message||'CSV processed.');
   setCsvResults(Array.isArray(out?.created)?out.created:[]);
   setCsvPreview(null);
   await load(commId);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function searchFreelancers(e:React.FormEvent){
  e.preventDefault();
  setBusy(true);setErr('');setSearchDone(false);
  try{
   const out=await mutate('poblancer/v1/community/membership',session,{action:'search_freelancers',query:searchQ});
   setSearchResults(Array.isArray(out?.results)?out.results:[]);
   setSearchDone(true);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function proposeMember(freelancerUserId:number){
  if(!commId)return;
  setBusy(true);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/community/membership',session,{
    action:'propose_member',
    community_id:commId,
    freelancer_user_id:freelancerUserId,
    training_confirmed:false,
   });
   setMsg(out?.message||'Invitation sent to freelancer.');
   await load(commId);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 async function memberAction(badgeId:number,action:'recommend_mentorship'|'request_removal'){
  if(!commId)return;
  const note=action==='request_removal'?prompt('Reason for requesting removal from your community:','Inactive or incorrect affiliation'):prompt('Optional mentorship note for quality assurance team:','Recommend portfolio & delivery coaching');
  if(note===null)return;
  setBusy(true);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/community/membership',session,{action,community_id:commId,badge_id:badgeId,note,reason:note});
   setMsg(out?.message||'Action recorded.');
   await load(commId);
  }catch(e){setErr((e as Error).message);}
  finally{setBusy(false);}
 }

 if(!data&&!err)return <section className="panel"><p role="status">Loading Community workspace…</p></section>;

 const affiliations:any[]=Array.isArray(data?.affiliations)?data.affiliations:[];
 const pendingConsents=affiliations.filter(a=>a.consent_status==='pending_freelancer');
 const comm=data?.active_community;

 return <section className="pob-community-dash" aria-labelledby="comm-dash-title">
  <div className="panel">
   <div className="panel-head">
    <div>
     <p className="eyebrow">{data?.exclusive?'POB Exclusive Community Leader':'Community Membership & Badges'}</p>
     <h1 id="comm-dash-title">{data?.exclusive&&comm?comm.name:'My Community'}</h1>
     <p className="pob-muted">Marketplace Category: <strong>{data?.tier}</strong>{data?.exclusive?' · Status: ★ POB Exclusive Freelancer':''}</p>
    </div>
    {data?.led_communities?.length>1&&<label className="pob-tz-picker">
     Managed Community
     <select value={commId} onChange={e=>{const next=Number(e.target.value);setCommId(next);load(next);}}>
      {data.led_communities.map((c:any)=><option key={c.id} value={c.id}>{c.name}</option>)}
     </select>
    </label>}
   </div>

   {pendingConsents.length>0&&<div className="pob-consent-banner" role="region" aria-label="Pending community affiliation requests">
    <strong>You have {pendingConsents.length} pending community affiliation request(s):</strong>
    {pendingConsents.map(p=><div key={p.id} className="pob-consent-row">
     <div><strong>{p.community_name}</strong> (Leader: {p.comm_leader||p.leader_name}) · Badge: {p.badge_name}</div>
     <div style={{display:'flex',gap:'8px',flexWrap:'wrap'}}>
      <button type="button" className="button primary" disabled={busy} onClick={()=>respondConsent(p.id,true)}>Confirm &amp; Show Badge</button>
      <button type="button" className="button" disabled={busy} onClick={()=>respondConsent(p.id,false)}>Decline</button>
     </div>
    </div>)}
   </div>}

   <div className="pob-filter-tabs" role="tablist" aria-label="My community navigation">
    <button type="button" role="tab" aria-selected={tab==='affiliations'} onClick={()=>setTab('affiliations')}>My Badges ({affiliations.length})</button>
    {data?.exclusive&&comm&&<>
     <button type="button" role="tab" aria-selected={tab==='members'} onClick={()=>setTab('members')}>Members ({data.members?.length||0})</button>
     <button type="button" role="tab" aria-selected={tab==='invite'} onClick={()=>setTab('invite')}>Invite Student</button>
     <button type="button" role="tab" aria-selected={tab==='csv'} onClick={()=>setTab('csv')}>Bulk CSV Upload</button>
     <button type="button" role="tab" aria-selected={tab==='propose'} onClick={()=>setTab('propose')}>Add Existing Freelancer</button>
     <button type="button" role="tab" aria-selected={tab==='sent'} onClick={()=>setTab('sent')}>Invitations ({data.invitations?.length||0})</button>
     <button type="button" role="tab" aria-selected={tab==='qa'} onClick={()=>setTab('qa')}>QA Summary</button>
    </>}
   </div>

   {msg&&<p className="pob-success" role="status">{msg}</p>}
   {err&&<p className="pob-error" role="alert">{err}</p>}
  </div>

  {tab==='affiliations'&&<section className="panel">
   <h2>Your Community Affiliations &amp; Badges</h2>
   <p className="pob-muted">Your marketplace category remains preserved independently of any community membership or certification badges.</p>
   {!affiliations.length?<p className="pob-muted">You do not have any community badges yet.</p>
   :<div className="pob-consult-list">
    {affiliations.map((a:any)=><article key={a.id} className="panel">
     <div className="pob-card-top">
      <div>
       <strong>{a.badge_name}</strong>
       <p className="pob-meta-line">Community: {a.community_name} · Leader: {a.leader_name||a.comm_leader} · Consent: <strong>{a.consent_status}</strong> · Display: <strong>{a.display_status}</strong></p>
      </div>
      <a className="button" href={'/communities/'+encodeURIComponent(a.community_slug)}>View Community Page</a>
     </div>
    </article>)}
   </div>}
  </section>}

  {data?.exclusive&&comm&&tab==='members'&&<section className="panel">
   <div className="panel-head">
    <h2>Community Members &amp; Marketplace Performance</h2>
    <a className="button" href={'/communities/'+encodeURIComponent(comm.slug)}>Open Public Community Page ↗</a>
   </div>
   <p className="pob-muted">Displays community-approved members with aggregate marketplace orders and consultancy completion counts. Private phone numbers, customer details, and messages remain strictly private.</p>
   {!data.members?.length?<p className="pob-muted">No members in this community yet.</p>
   :<div className="table-scroll">
    <table>
     <thead><tr><th>Freelancer</th><th>Category</th><th>Badge Status</th><th>Paid Orders</th><th>Consultations</th><th>Actions</th></tr></thead>
     <tbody>
      {data.members.map((m:any)=><tr key={m.badge_id}>
       <td><strong>{m.name}</strong>{m.profile_slug&&<> · <a href={'/freelancer/'+encodeURIComponent(m.profile_slug)}>Profile ↗</a></>}</td>
       <td>{m.tier}</td>
       <td><span className="badge">{m.consent_status}</span> <small>{m.verification_status}</small>{m.mentorship_requested&&<small> · Mentorship recommended</small>}{m.removal_requested&&<small> · Removal pending</small>}</td>
       <td>{m.paid_orders_count}</td>
       <td>{m.consultancy_metrics?`${m.consultancy_metrics.completed_consultations||0} completed / ${m.consultancy_metrics.confirmed_consultations||0} confirmed`:'-'}</td>
       <td style={{display:'flex',gap:'6px',flexWrap:'wrap'}}>
        <button type="button" className="button" disabled={busy||m.mentorship_requested} onClick={()=>memberAction(m.badge_id,'recommend_mentorship')}>Recommend Mentorship</button>
        <button type="button" className="button" disabled={busy||m.removal_requested} onClick={()=>memberAction(m.badge_id,'request_removal')}>Request Removal</button>
       </td>
      </tr>)}
     </tbody>
    </table>
   </div>}
  </section>}

  {data?.exclusive&&comm&&tab==='invite'&&<section className="panel">
   <h2>Invite Trained Student (Individual Link)</h2>
   <p className="pob-muted">Students complete normal POBlancer registration, accept marketplace terms, and confirm their community affiliation. No duplicate accounts or hidden passwords are created.</p>
   <form className="pob-consult-fields" onSubmit={sendSingleInvite}>
    <div className="pob-grid-2">
     <label>Student Full Name * <input type="text" required minLength={2} maxLength={160} value={stuName} onChange={e=>setStuName(e.target.value)} placeholder="e.g. Chinedu Okafor"/></label>
     <label>Student Email Address * <input type="email" required value={stuEmail} onChange={e=>setStuEmail(e.target.value)} placeholder="student@example.com"/></label>
    </div>
    <label>Training Specialization / Track <input type="text" maxLength={190} value={stuProg} onChange={e=>setStuProg(e.target.value)} placeholder={comm.specialization||'e.g. Motion Graphics & Video Editing'}/></label>
    <label className="pob-checkbox-row">
     <input type="checkbox" checked={stuConfirmed} onChange={e=>setStuConfirmed(e.target.checked)}/>
     <span>Confirm student completed approved training (eligible for <strong>POB Internally Trained Freelancer</strong> category with {comm.name} badge)</span>
    </label>
    <button type="submit" className="button primary" disabled={busy}>{busy?'Generating Invitation…':'Create Expiring Invitation Link'}</button>
   </form>
   {lastInvite&&<div className="pob-req-callout" style={{marginTop:'14px'}}>
    <strong>Review Recipient &amp; Registration Link (expires in 14 days):</strong>
    <p className="pob-meta-line" style={{margin:'6px 0'}}>Student: <strong>{lastInvite.student_name}</strong> ({lastInvite.student_email}){lastInvite.training_program?' · Track: '+lastInvite.training_program:''} · Proposed Category: <strong>{lastInvite.training_confirmed?'POB Internally Trained Freelancer':'Selected during registration'}</strong></p>
    <p style={{wordBreak:'break-all',margin:'6px 0'}}>{lastInvite.invite_url}</p>
    <div style={{display:'flex',gap:'8px',flexWrap:'wrap'}}>
     <button type="button" className="button" onClick={()=>navigator.clipboard?.writeText(lastInvite.invite_url)}>Copy Link</button>
     <button type="button" className="button primary" disabled={busy||Boolean(lastInvite.emailed_to)} onClick={()=>sendInviteEmail(Number(lastInvite.id),lastInvite.invite_url)}>{lastInvite.emailed_to?'Invitation Email Sent':'Send Invitation Email'}</button>
    </div>
   </div>}
  </section>}

  {data?.exclusive&&comm&&tab==='csv'&&<section className="panel">
   <h2>Bulk Student Invitations (CSV Upload)</h2>
   <p className="pob-muted">Upload or paste a CSV formatted as <code>Name,Email,Training Program</code>. We validate rows, catch duplicates, check existing accounts, and preview before generating invitation links.</p>
   <div className="pob-consult-fields">
    <label>Upload CSV File <input type="file" accept=".csv,text/csv" onChange={async e=>{const f=e.target.files?.[0];if(f)setCsvText(await f.text());}}/></label>
    <label>Or Paste CSV Rows <textarea rows={5} value={csvText} onChange={e=>setCsvText(e.target.value)} placeholder={"Name,Email,Training Program\nAdaeze Obi,adaeze@example.com,UI Design"}/></label>
    <label className="pob-checkbox-row">
     <input type="checkbox" checked={csvConfirmed} onChange={e=>setCsvConfirmed(e.target.checked)}/>
     <span>Confirm listed students completed approved training</span>
    </label>
    <div style={{display:'flex',gap:'10px',flexWrap:'wrap'}}>
     <button type="button" className="button" disabled={busy||!csvText.trim()} onClick={previewCsv}>Preview &amp; Validate CSV</button>
     {csvPreview&&csvPreview.some(r=>r.state==='ready')&&<button type="button" className="button primary" disabled={busy} onClick={processCsv}>Generate Invitations ({csvPreview.filter(r=>r.state==='ready').length} ready)</button>}
    </div>
   </div>
   {csvPreview&&<div className="table-scroll" style={{marginTop:'14px'}}>
    <table>
     <thead><tr><th>Row</th><th>Name</th><th>Email</th><th>Status</th><th>Detail</th></tr></thead>
     <tbody>{csvPreview.map((r,i)=><tr key={i}><td>{r.row}</td><td>{r.name}</td><td>{r.email}</td><td><span className="badge">{r.state}</span></td><td>{r.reason}</td></tr>)}</tbody>
    </table>
   </div>}
   {csvResults&&csvResults.length>0&&<div className="pob-req-callout" style={{marginTop:'14px'}}>
    <div style={{display:'flex',justifyContent:'space-between',alignItems:'center',gap:'10px',flexWrap:'wrap',marginBottom:'8px'}}>
     <strong>Generated {csvResults.length} individual registration link(s) (no bulk emails sent):</strong>
     <button type="button" className="button primary" onClick={downloadBulkLinksCsv}>Download Links CSV</button>
    </div>
    <ul>{csvResults.map((c:any)=><li key={c.id}>{c.student_name} ({c.student_email}): <code>{c.invite_url}</code></li>)}</ul>
   </div>}
  </section>}

  {data?.exclusive&&comm&&tab==='propose'&&<section className="panel">
   <h2>Propose Existing Freelancer for {comm.name}</h2>
   <p className="pob-muted">Search existing published POBlancer freelancers. The freelancer must confirm the affiliation from their own dashboard before the badge becomes publicly visible.</p>
   <form className="pob-inline-form" onSubmit={searchFreelancers}>
    <input type="search" minLength={2} required value={searchQ} onChange={e=>setSearchQ(e.target.value)} placeholder="Search by freelancer name or specialty…"/>
    <button type="submit" className="button primary" disabled={busy}>Search Freelancers</button>
   </form>
   {searchDone&&(!searchResults.length?<p className="pob-muted">No matching freelancers found.</p>
   :<ul className="pob-search-results" style={{marginTop:'12px',listStyle:'none',padding:0,display:'grid',gap:'8px'}}>
    {searchResults.map(f=><li key={f.user_id} className="pob-weekly-row">
     <div><strong>{f.name}</strong> · <small>{f.tier}</small></div>
     <button type="button" className="button" disabled={busy} onClick={()=>proposeMember(f.user_id)}>Invite to Community</button>
    </li>)}
   </ul>)}
  </section>}

  {data?.exclusive&&comm&&tab==='sent'&&<section className="panel">
   <h2>Student Invitations History</h2>
   {!data.invitations?.length?<p className="pob-muted">No invitations created yet.</p>
   :<div className="table-scroll">
    <table>
     <thead><tr><th>Student</th><th>Email</th><th>Program</th><th>Status</th><th>Expires (UTC)</th><th>Action</th></tr></thead>
     <tbody>{data.invitations.map((inv:any)=><tr key={inv.id}><td>{inv.student_name}</td><td>{inv.student_email}</td><td>{inv.training_program}</td><td><span className="badge">{inv.status}</span></td><td>{inv.expires_at}</td><td>{inv.status==='pending'&&<button type="button" className="button" disabled={busy} onClick={()=>sendInviteEmail(Number(inv.id))}>Send Invitation Email</button>}</td></tr>)}</tbody>
    </table>
   </div>}
  </section>}

  {data?.exclusive&&comm&&tab==='qa'&&data?.qa_summary&&<section className="panel">
   <h2>Community Quality Assurance Summary</h2>
   <p className="pob-muted">Scoped exclusively to {comm.name}. Private internal scores and unrelated customer/payment records are excluded.</p>
   <div className="pob-grid-3" style={{marginTop:'12px'}}>
    <article className="panel"><span>Active Members</span><strong>{data.qa_summary.active_members}</strong></article>
    <article className="panel"><span>New Members (30d)</span><strong>{data.qa_summary.new_members_30d}</strong></article>
    <article className="panel"><span>Completed Paid Projects</span><strong>{data.qa_summary.completed_paid_projects}</strong></article>
    <article className="panel"><span>Confirmed Consultations</span><strong>{data.qa_summary.consultancies_confirmed}</strong></article>
    <article className="panel"><span>Completed Consultations</span><strong>{data.qa_summary.consultancies_completed}</strong></article>
    <article className="panel"><span>Members Needing Mentorship</span><strong>{data.qa_summary.members_requiring_mentorship}</strong></article>
   </div>
   {data.qa_notes?.length>0&&<div style={{marginTop:'16px'}}>
    <h3>Recommendations &amp; Mentorship Guidance</h3>
    <ul>{data.qa_notes.map((n:any,i:number)=><li key={i}>Member #{n.freelancer_user_id}{n.specialization?' ('+n.specialization+')':''}: {n.recommendations||'Scheduled for review'}{n.mentorship_required?' [Mentorship flagged]':''}</li>)}</ul>
   </div>}
  </section>}
 </section>;
}
