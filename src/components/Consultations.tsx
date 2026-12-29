'use client';
import {useCallback,useEffect,useMemo,useState} from 'react';
import {api,type Session} from '../lib/client';
import {mutate} from './ScreenTools';

type SlotInfo={utc:string;iso:string;date:string;time:string;label:string;tz:string};
type RequestItem={
 id:number;
 ref_code:string;
 request_type:'call'|'consultancy';
 customer_user_id:number;
 customer_name:string;
 freelancer_user_id:number;
 freelancer_name:string;
 service_id:number;
 service_title:string;
 package_key:string;
 package_label:string;
 amount:number;
 amount_cents:number;
 currency:string;
 purpose:string;
 requirements:string;
 comm_method:string;
 comm_method_label:string;
 duration_mins:number;
 slot:SlotInfo|null;
 slot_end:SlotInfo|null;
 proposed_slot:SlotInfo|null;
 proposed_by_user_id:number;
 status:string;
 reservation_expires_at:SlotInfo|null;
 wc_order_id:number;
 service_order_id:number;
 message_thread_id:number;
 customer_contact_note:string;
 freelancer_contact_note:string;
 cancellation_reason:string;
 late_payment_flag:boolean;
 created_at:SlotInfo|null;
};

type WeeklyWindow={start:string;end:string};
type AvailabilityConfig={
 timezone:string;
 calls_enabled:boolean;
 slot_interval_mins:number;
 buffer_mins:number;
 min_notice_hours:number;
 weekly:Record<string,WeeklyWindow[]>;
};

const DAYS:[string,string][]=[['mon','Monday'],['tue','Tuesday'],['wed','Wednesday'],['thu','Thursday'],['fri','Friday'],['sat','Saturday'],['sun','Sunday']];
const STATUS_LABELS:Record<string,string>={
 pending:'Pending Call Request',
 pending_consultant:'Awaiting Consultant Confirmation',
 reschedule_proposed:'New Time Proposed',
 accepted:'Call Confirmed',
 awaiting_payment:'Awaiting Checkout Payment',
 confirmed:'Confirmed Booking',
 completed:'Completed',
 declined:'Declined',
 cancelled:'Cancelled',
 expired:'Reservation Expired',
 payment_failed:'Payment Failed',
 late_payment_conflict:'Payment Conflict (Under Staff Review)',
};

function money(amount:number,currency='NGN'){
 if(!amount)return 'Free';
 return (currency==='NGN'?'₦':currency+' ')+Number(amount).toLocaleString('en-NG');
}

export default function Consultations({session,role,selectedId=0,onDirty}:{session:Session;role:'freelancer'|'employer';selectedId?:number;onDirty?:()=>void}){
 const [data,setData]=useState<any>(null),[err,setErr]=useState(''),[msg,setMsg]=useState(''),[busyId,setBusyId]=useState<number>(0);
 const [tab,setTab]=useState<'all'|'calls'|'consultancies'|'upcoming'|'submitted'|'closed'|'availability'>('all');
 const [focusItem,setFocusItem]=useState<number>(selectedId);
 const [auditRows,setAuditRows]=useState<any[]>([]);
 const [reschedId,setReschedId]=useState<number>(0);
 const [reschedDate,setReschedDate]=useState('');
 const [reschedTime,setReschedTime]=useState('10:00');
 const [reschedNote,setReschedNote]=useState('');
 const [contactDrafts,setContactDrafts]=useState<Record<number,string>>({});
 const [threadDrafts,setThreadDrafts]=useState<Record<number,string>>({});
 const [avail,setAvail]=useState<AvailabilityConfig|null>(null);
 const [savingAvail,setSavingAvail]=useState(false);

 const load=useCallback(async(idToFetch=focusItem)=>{
  if(!session?.nonce)return;
  try{
   const q=new URLSearchParams({view:role==='employer'?'customer':'freelancer'});
   if(idToFetch>0)q.set('id',String(idToFetch));
   const out=await api('consultancy?'+q.toString(),session.nonce);
   setData(out);
   if(out?.availability)setAvail(out.availability);
   if(Array.isArray(out?.audit))setAuditRows(out.audit);
  }catch(e){setErr((e as Error).message);}
 },[session?.nonce,role,focusItem]);

 useEffect(()=>{load(selectedId||focusItem);},[load,selectedId,focusItem]);

 async function runAction(id:number,action:string,extra:Record<string,unknown>={}){
  setBusyId(id);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/consultancy',session,{id,action,...extra});
   setMsg(out?.message||'Appointment updated.');
   await load(id);
   onDirty?.();
  }catch(e){setErr((e as Error).message);}
  finally{setBusyId(0);}
 }

 async function startCheckout(bookingId:number){
  setBusyId(bookingId);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/consultancy/checkout',session,{booking_id:bookingId,replace_cart:true});
   if(out?.ok){
    location.assign('/checkout');
    return;
   }
   throw new Error(out?.message||'Unable to start checkout.');
  }catch(e){setErr((e as Error).message);setBusyId(0);}
 }

 async function saveAvailability(){
  if(!avail)return;
  setSavingAvail(true);setErr('');setMsg('');
  try{
   const out=await mutate('poblancer/v1/consultancy/availability',session,avail);
   if(out?.availability)setAvail(out.availability);
   setMsg(out?.message||'Availability settings updated.');
   await load();
  }catch(e){setErr((e as Error).message);}
  finally{setSavingAvail(false);}
 }

 async function saveTimezone(tz:string){
  setErr('');setMsg('');
  try{
   await mutate('poblancer/v1/consultancy',session,{action:'set_timezone',timezone:tz});
   setMsg('Time zone updated to '+tz+'.');
   await load();
  }catch(e){setErr((e as Error).message);}
 }

 const items:RequestItem[]=useMemo(()=>Array.isArray(data?.items)?data.items:[], [data]);
 const submittedCalls:RequestItem[]=useMemo(()=>Array.isArray(data?.submitted_calls)?data.submitted_calls:[], [data]);

 const filtered=useMemo(()=>{
  if(tab==='submitted')return submittedCalls;
  return items.filter(item=>{
   if(tab==='calls')return item.request_type==='call';
   if(tab==='consultancies')return item.request_type==='consultancy';
   if(tab==='upcoming')return ['accepted','confirmed','awaiting_payment','reschedule_proposed'].includes(item.status);
   if(tab==='closed')return ['completed','declined','cancelled','expired','payment_failed','late_payment_conflict'].includes(item.status);
   return true;
  });
 },[items,submittedCalls,tab]);

 if(!data&&!err)return <section className="panel"><p role="status">Loading Calls &amp; Consultations…</p></section>;

 return <section className="pob-consult-dashboard" aria-labelledby="consult-dash-title">
  <div className="panel">
   <div className="panel-head">
    <div>
     <p className="eyebrow">{role==='freelancer'?'Freelancer Schedule':'Customer Appointments'}</p>
     <h1 id="consult-dash-title">Calls &amp; Consultations</h1>
    </div>
    {data?.timezone&&<label className="pob-tz-picker">
     Display Time Zone
     <select value={data.timezone} onChange={e=>saveTimezone(e.target.value)}>
      {(data.timezones||['Africa/Lagos']).map((tz:string)=><option key={tz} value={tz}>{tz}</option>)}
     </select>
    </label>}
   </div>
   <p className="pob-muted">
    {role==='freelancer'
     ?'Respond to incoming call requests, confirm consultancy appointments, adjust schedules, share private call details, and manage availability.'
     :'Track submitted call requests, approve rescheduled times, complete payment for confirmed paid consultations, and view meeting details.'}
   </p>

   <div className="pob-filter-tabs" role="tablist" aria-label="Calls and consultations views">
    <button type="button" role="tab" aria-selected={tab==='all'} onClick={()=>setTab('all')}>All ({items.length})</button>
    <button type="button" role="tab" aria-selected={tab==='upcoming'} onClick={()=>setTab('upcoming')}>Active &amp; Upcoming</button>
    <button type="button" role="tab" aria-selected={tab==='calls'} onClick={()=>setTab('calls')}>Call Requests</button>
    <button type="button" role="tab" aria-selected={tab==='consultancies'} onClick={()=>setTab('consultancies')}>Consultancies</button>
    {role==='freelancer'&&<button type="button" role="tab" aria-selected={tab==='submitted'} onClick={()=>setTab('submitted')}>Sent by You ({submittedCalls.length})</button>}
    <button type="button" role="tab" aria-selected={tab==='closed'} onClick={()=>setTab('closed')}>Completed &amp; Closed</button>
    {role==='freelancer'&&<button type="button" role="tab" aria-selected={tab==='availability'} onClick={()=>setTab('availability')}>Availability Settings</button>}
   </div>

   {msg&&<p className="pob-success" role="status">{msg}</p>}
   {err&&<p className="pob-error" role="alert">{err}</p>}
  </div>

  {tab==='availability'&&avail&&role==='freelancer'?<section className="panel pob-avail-panel">
   <h2>Default Call &amp; Consultancy Availability</h2>
   <label className="pob-checkbox-row">
    <input type="checkbox" checked={avail.calls_enabled} onChange={e=>setAvail({...avail,calls_enabled:e.target.checked})}/>
    <span>Allow clients and fellow freelancers to send <strong>Request a Call</strong> inquiries from your profile and gigs</span>
   </label>

   <div className="pob-grid-3">
    <label>
     Default Time Zone
     <select value={avail.timezone} onChange={e=>setAvail({...avail,timezone:e.target.value})}>
      {(data?.timezones||['Africa/Lagos']).map((tz:string)=><option key={tz} value={tz}>{tz}</option>)}
     </select>
    </label>
    <label>
     Minimum Notice (Hours)
     <input type="number" min={0} max={168} value={avail.min_notice_hours} onChange={e=>setAvail({...avail,min_notice_hours:Number(e.target.value)})}/>
    </label>
    <label>
     Buffer Between Sessions (Mins)
     <input type="number" min={0} max={60} step={5} value={avail.buffer_mins} onChange={e=>setAvail({...avail,buffer_mins:Number(e.target.value)})}/>
    </label>
   </div>

   <div className="pob-weekly-box">
    <strong>Weekly Call &amp; Consultancy Hours ({avail.timezone})</strong>
    <div className="pob-weekly-grid">
     {DAYS.map(([key,label])=>{
      const win=avail.weekly[key]?.[0];
      const active=Boolean(win);
      return <div className="pob-weekly-row" key={key}>
       <label className="pob-day-check">
        <input type="checkbox" checked={active} onChange={e=>setAvail({...avail,weekly:{...avail.weekly,[key]:e.target.checked?[{start:'09:00',end:'17:00'}]:[]}})}/>
        <span>{label}</span>
       </label>
       {active?<div className="pob-day-times">
        <input type="time" value={win.start} onChange={e=>setAvail({...avail,weekly:{...avail.weekly,[key]:[{...win,start:e.target.value}]}})}/>
        <span>to</span>
        <input type="time" value={win.end} onChange={e=>setAvail({...avail,weekly:{...avail.weekly,[key]:[{...win,end:e.target.value}]}})}/>
       </div>:<span className="pob-day-off">Unavailable</span>}
      </div>;
     })}
    </div>
   </div>

   <button type="button" className="button primary" disabled={savingAvail} onClick={saveAvailability}>
    {savingAvail?'Saving Availability…':'Save Availability Settings'}
   </button>
  </section>
  :<div className="pob-consult-list">
   {!filtered.length?<section className="panel"><p className="pob-muted">No call requests or consultancy bookings match this filter yet.</p></section>
   :filtered.map(item=>{
    const isConsultantSide=item.freelancer_user_id===Number(data?.user_id);
    const isCustomerSide=item.customer_user_id===Number(data?.user_id);
    const busy=busyId===item.id;
    const canProposerWait=item.status==='reschedule_proposed'&&item.proposed_by_user_id===Number(data?.user_id);
    const myContact=isConsultantSide?item.freelancer_contact_note:item.customer_contact_note;
    const otherContact=isConsultantSide?item.customer_contact_note:item.freelancer_contact_note;
    const otherLabel=isConsultantSide?item.customer_name:item.freelancer_name;
    const draftVal=contactDrafts[item.id]??myContact;
    const isHighlighted=focusItem===item.id;

    return <article key={item.id} className={'panel pob-consult-card'+(isHighlighted?' pob-card-focused':'')}>
     <header className="pob-card-top">
      <div>
       <div className="pob-badges">
        <span className="pob-badge">{item.ref_code}</span>
        <span className={'pob-badge pob-type-'+item.request_type}>{item.request_type==='call'?'Call Request':'Consultancy Booking'}</span>
        <span className={'pob-status pob-status-'+item.status}>{STATUS_LABELS[item.status]||item.status}</span>
       </div>
       <h2>{item.service_title||item.purpose}</h2>
       <p className="pob-meta-line">
        {isConsultantSide?'Client: ':'Consultant: '}<strong>{otherLabel}</strong>
        {' · '}{item.comm_method_label}
        {' · '}{item.duration_mins} mins
        {item.request_type==='consultancy'&&<> · <strong>{money(item.amount,item.currency)}</strong>{item.package_label?' ('+item.package_label+')':''}</>}
       </p>
      </div>
      <div className="pob-slot-box">
       <span>Scheduled Time ({item.slot?.tz||data?.timezone})</span>
       <strong>{item.slot?.label||'Pending'}</strong>
       {item.proposed_slot&&<p className="pob-proposed-pill">Proposed time: {item.proposed_slot.label}</p>}
       {item.status==='awaiting_payment'&&item.reservation_expires_at&&<p className="pob-expiry-note">Held until: {item.reservation_expires_at.label}</p>}
      </div>
     </header>

     <div className="pob-consult-body">
      <p><strong>Agenda / Requirements:</strong> {item.requirements}</p>
      {item.cancellation_reason&&<p className="pob-muted"><strong>Reason:</strong> {item.cancellation_reason}</p>}
      {item.wc_order_id>0&&<p className="pob-muted">Checkout Order #{item.wc_order_id}{item.service_order_id>0?' · Linked Service Order #'+item.service_order_id:''}</p>}

      {item.status==='late_payment_conflict'&&<p className="pob-error" role="alert">
       Payment arrived after this reservation expired or conflicted with another confirmed appointment. Our team is reviewing this case and will either confirm an updated time or process a refund.
      </p>}

      <div className="pob-private-contact-box">
       <p className="pob-private-heading">Private Contact &amp; Meeting Details (visible only to you and {otherLabel})</p>
       {otherContact&&<p><strong>{otherLabel} shared:</strong> {otherContact}</p>}
       <div className="pob-inline-form">
        <input type="text" maxLength={240} value={draftVal} onChange={e=>setContactDrafts({...contactDrafts,[item.id]:e.target.value})} placeholder="Optional phone, WhatsApp, or private meeting link (Zoom/Meet)"/>
        <button type="button" className="button" disabled={busy} onClick={()=>runAction(item.id,'update_contact_note',{contact_note:draftVal})}>Save Private Info</button>
       </div>
      </div>
     </div>

     <div className="pob-card-actions">
      {isConsultantSide&&((item.request_type==='call'&&item.status==='pending')||(item.request_type==='consultancy'&&item.status==='pending_consultant'))&&<>
       <button type="button" className="button primary" disabled={busy} onClick={()=>runAction(item.id,'accept')}>Accept Request</button>
       <button type="button" className="button" disabled={busy} onClick={()=>{const r=prompt('Optional reason for declining:','Schedule unavailable');if(r!==null)runAction(item.id,'decline',{reason:r});}}>Decline</button>
      </>}

      {isCustomerSide&&item.request_type==='consultancy'&&item.status==='awaiting_payment'&&item.amount_cents>0&&<button type="button" className="button primary" disabled={busy} onClick={()=>startCheckout(item.id)}>
       {busy?'Opening Checkout…':'Proceed to Payment ('+money(item.amount,item.currency)+')'}
      </button>}

      {item.status==='reschedule_proposed'&&!canProposerWait&&<button type="button" className="button primary" disabled={busy} onClick={()=>runAction(item.id,'accept_reschedule')}>Accept Proposed Time</button>}
      {canProposerWait&&<span className="pob-muted">Waiting for {otherLabel} to respond to your proposed time.</span>}

      {!['completed','cancelled','declined','expired','late_payment_conflict'].includes(item.status)&&<>
       <button type="button" className="button" disabled={busy} onClick={()=>{setReschedId(reschedId===item.id?0:item.id);setReschedDate(item.slot?.date||'');setReschedTime(item.slot?.time||'10:00');}}>
        {reschedId===item.id?'Hide Reschedule':'Propose Another Time'}
       </button>
       <button type="button" className="button" disabled={busy} onClick={()=>{const r=prompt('Reason for cancellation:','');if(r!==null)runAction(item.id,'cancel',{reason:r});}}>Cancel</button>
      </>}

      {['accepted','confirmed'].includes(item.status)&&<button type="button" className="button" disabled={busy} onClick={()=>runAction(item.id,'complete')}>Mark Completed</button>}

      <button type="button" className="button" onClick={()=>{const next=isHighlighted?0:item.id;setFocusItem(next);if(next>0)load(next);}}>
       {isHighlighted?'Hide Timeline':'Audit & Messages'}
      </button>
     </div>

     {reschedId===item.id&&<form className="pob-resched-form" onSubmit={async e=>{
      e.preventDefault();
      await runAction(item.id,'propose_reschedule',{proposed_date:reschedDate,proposed_time:reschedTime,timezone:data?.timezone,note:reschedNote});
      setReschedId(0);setReschedNote('');
     }}>
      <label>New Date <input type="date" required value={reschedDate} onChange={e=>setReschedDate(e.target.value)}/></label>
      <label>New Time ({data?.timezone}) <input type="time" required value={reschedTime} onChange={e=>setReschedTime(e.target.value)}/></label>
      <label>Message / Note <input type="text" maxLength={240} value={reschedNote} onChange={e=>setReschedNote(e.target.value)} placeholder="Optional note explaining the reschedule"/></label>
      <button type="submit" className="button primary" disabled={busy}>Send Proposed Time</button>
     </form>}

     {isHighlighted&&<div className="pob-detail-drawer">
      <div className="pob-inline-form">
       <input type="text" maxLength={1000} value={threadDrafts[item.id]||''} onChange={e=>setThreadDrafts({...threadDrafts,[item.id]:e.target.value})} placeholder={'Send direct message to '+otherLabel+'…'}/>
       <button type="button" className="button" disabled={busy} onClick={async()=>{await runAction(item.id,'send_thread_reply',{message:threadDrafts[item.id]||''});setThreadDrafts({...threadDrafts,[item.id]:''});}}>Send Message</button>
       <a className="button" href="#messages">Open Inbox</a>
      </div>
      {auditRows.length>0&&<ul className="pob-audit-list">
       {auditRows.map((a:any)=><li key={a.id}><span>{a.created_at} UTC</span> · <strong>{a.event_type.replaceAll('_',' ')}</strong> ({a.actor_role}){a.note?': '+a.note:''}</li>)}
      </ul>}
     </div>}
    </article>;
   })}
  </div>}
 </section>;
}
