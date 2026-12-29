'use client';
import {type ReactNode,useEffect,useRef,useState} from 'react';
import {getSession} from '../../lib/client';
import {mutate} from '../ScreenTools';

type SlotOption={date:string;time:string;label:string;utc_start:string;utc_end:string;host_label:string};
type DaySlots={date:string;label:string;slots:SlotOption[]};
type GigBooking={
 booking_enabled:boolean;
 is_free:boolean;
 duration_mins:number;
 meeting_method:string;
 method_label:string;
 min_notice_hours:number;
 timezone:string;
 requirements:string;
 price_type:string;
 fixed_price:number;
 packages:{key:string;name:string;price:number;description:string}[];
 currency:string;
};

const TIMEZONES=['Africa/Lagos','Africa/Accra','Africa/Nairobi','Africa/Johannesburg','Europe/London','America/New_York','America/Chicago','UTC'];

export function RequestCallButton({targetId,kind,title}:{targetId:number;kind:'freelancer'|'service';title:string}){
 const dialog=useRef<HTMLDialogElement>(null);
 const [open,setOpen]=useState(false),[allowed,setAllowed]=useState<boolean>(true),[methods,setMethods]=useState<Record<string,string>>({video_call:'Video Call',google_meet:'Google Meet',zoom:'Zoom',phone:'Phone Call',whatsapp:'WhatsApp Call',platform_message:'POBlancer Messages'});
 const [purpose,setPurpose]=useState(''),[requirements,setRequirements]=useState(''),[method,setMethod]=useState('video_call'),[date,setDate]=useState(''),[time,setTime]=useState('10:00'),[tz,setTz]=useState('Africa/Lagos'),[contactNote,setContactNote]=useState(''),[honeypot,setHoneypot]=useState('');
 const [busy,setBusy]=useState(false),[error,setError]=useState(''),[notice,setNotice]=useState('');

 useEffect(()=>{
  let active=true;
  fetch('/api/public/consultancy?id='+targetId).then(r=>r.json()).then(d=>{
   if(!active)return;
   if(typeof d?.calls_enabled==='boolean')setAllowed(d.calls_enabled);
   if(d?.methods)setMethods(d.methods);
  }).catch(()=>{});
  const tomorrow=new Date(Date.now()+86400000);
  setDate(tomorrow.toISOString().slice(0,10));
  return()=>{active=false;};
 },[targetId]);

 useEffect(()=>{
  const node=dialog.current;
  if(!node)return;
  if(open&&!node.open)node.showModal();
  if(!open&&node.open)node.close();
 },[open]);

 async function start(){
  const s=await getSession();
  if(!s.authenticated){location.assign('/login?redirect='+encodeURIComponent(location.pathname+location.search));return;}
  setError('');setNotice('');setOpen(true);
 }

 async function submit(e:React.FormEvent){
  e.preventDefault();
  setBusy(true);setError('');setNotice('');
  try{
   const s=await getSession();
   if(!s.authenticated||!s.nonce){location.assign('/login?redirect='+encodeURIComponent(location.pathname));return;}
   const out=await mutate('poblancer/v1/consultancy',s,{
    action:'request_call',
    service_id:kind==='service'?targetId:0,
    listing_id:kind==='freelancer'?targetId:0,
    purpose,
    requirements,
    comm_method:method,
    preferred_date:date,
    preferred_time:time,
    timezone:tz,
    contact_note:contactNote,
    website:honeypot,
   });
   setNotice(out?.message||'Call request submitted. Manage it in your Calls & Consultations dashboard.');
   setPurpose('');setRequirements('');setContactNote('');
  }catch(err){setError((err as Error).message);}
  finally{setBusy(false);}
 }

 if(!allowed)return null;

 return <>
  <button type="button" className="detail-call-btn" onClick={start}>Request a Call</button>
  <dialog ref={dialog} className="public-action-dialog" onClose={()=>setOpen(false)} aria-label={'Request a Call - '+title}>
   <button type="button" className="public-action-close" aria-label="Close" onClick={()=>setOpen(false)}>×</button>
   <h2>Request a Call</h2>
   <p>Arrange a short introductory or project discussion call regarding <strong>{title}</strong>.</p>
   {notice?<div className="pob-modal-success">
    <p role="status">{notice}</p>
    <a className="button primary" href="/workspace#consultations">Open Calls &amp; Consultations</a>
   </div>:<form onSubmit={submit}>
    <fieldset disabled={busy}>
     <input type="text" name="website" value={honeypot} onChange={e=>setHoneypot(e.target.value)} tabIndex={-1} autoComplete="off" style={{position:'absolute',left:'-9999px',opacity:0}} aria-hidden="true"/>
     <label>
      Call Purpose *
      <input type="text" required minLength={5} maxLength={240} value={purpose} onChange={e=>setPurpose(e.target.value)} placeholder="e.g. Discuss social media video campaign scope"/>
     </label>
     <label>
      Project or Discussion Details *
      <textarea required minLength={10} maxLength={4000} rows={3} value={requirements} onChange={e=>setRequirements(e.target.value)} placeholder="Outline your timeline, deliverables, or questions for the call."/>
     </label>
     <div className="pob-grid-2">
      <label>
       Preferred Date *
       <input type="date" required value={date} onChange={e=>setDate(e.target.value)}/>
      </label>
      <label>
       Preferred Time *
       <input type="time" required value={time} onChange={e=>setTime(e.target.value)}/>
      </label>
     </div>
     <div className="pob-grid-2">
      <label>
       Communication Method *
       <select value={method} onChange={e=>setMethod(e.target.value)}>
        {Object.entries(methods).map(([k,v])=><option key={k} value={k}>{v}</option>)}
       </select>
      </label>
      <label>
       Your Time Zone
       <select value={tz} onChange={e=>setTz(e.target.value)}>
        {TIMEZONES.map(zone=><option key={zone} value={zone}>{zone}</option>)}
       </select>
      </label>
     </div>
     <label>
      Optional Private Phone, WhatsApp, or Meeting Note (only visible to both parties)
      <input type="text" maxLength={240} value={contactNote} onChange={e=>setContactNote(e.target.value)} placeholder="e.g. WhatsApp +234... or preferred handle"/>
     </label>
     <button type="submit" className="button primary">{busy?'Sending Request…':'Send Call Request'}</button>
    </fieldset>
    {error&&<p role="alert">{error}</p>}
   </form>}
  </dialog>
 </>;
}

export function BookConsultancyWidget({serviceId,packageIndex=0,children}:{serviceId:number;packageIndex?:number;children:ReactNode}){
 const dialog=useRef<HTMLDialogElement>(null);
 const [booking,setBooking]=useState<GigBooking|null>(null);
 const [open,setOpen]=useState(false);
 const [days,setDays]=useState<DaySlots[]>([]);
 const [selectedDay,setSelectedDay]=useState('');
 const [selectedSlot,setSelectedSlot]=useState('');
 const [tz,setTz]=useState('Africa/Lagos');
 const [topic,setTopic]=useState('');
 const [contactNote,setContactNote]=useState('');
 const [loadingSlots,setLoadingSlots]=useState(false);
 const [busy,setBusy]=useState(false),[error,setError]=useState(''),[notice,setNotice]=useState('');

 useEffect(()=>{
  let active=true;
  fetch('/api/public/consultancy?id='+serviceId).then(r=>r.json()).then(d=>{
   if(active&&d?.booking?.booking_enabled)setBooking(d.booking);
  }).catch(()=>{});
  return()=>{active=false;};
 },[serviceId]);

 useEffect(()=>{
  const node=dialog.current;
  if(!node)return;
  if(open&&!node.open)node.showModal();
  if(!open&&node.open)node.close();
 },[open]);

 async function loadSlots(zone:string){
  setLoadingSlots(true);setError('');
  try{
   const r=await fetch('/api/public/consultancy/slots?service_id='+serviceId+'&timezone='+encodeURIComponent(zone)+'&days=14');
   const out=await r.json();
   const list:DaySlots[]=Array.isArray(out?.days)?out.days:[];
   setDays(list);
   setSelectedDay(list[0]?.date||'');
   setSelectedSlot(list[0]?.slots?.[0]?.utc_start||'');
  }catch{setError('Could not load available appointment slots.');}
  finally{setLoadingSlots(false);}
 }

 async function openBooking(){
  const s=await getSession();
  if(!s.authenticated){location.assign('/login?redirect='+encodeURIComponent(location.pathname+location.search));return;}
  setError('');setNotice('');setOpen(true);
  await loadSlots(tz);
 }

 async function submitBooking(e:React.FormEvent){
  e.preventDefault();
  setBusy(true);setError('');setNotice('');
  try{
   const s=await getSession();
   if(!s.authenticated||!s.nonce){location.assign('/login?redirect='+encodeURIComponent(location.pathname));return;}
   const pkgKey=booking?.packages?.[packageIndex]?.key ?? (booking?.is_free ? 'free' : 'fixed');
   const out=await mutate('poblancer/v1/consultancy',s,{
    action:'request_consultancy',
    service_id:serviceId,
    package_key:pkgKey,
    utc_start:selectedSlot,
    timezone:tz,
    requirements:topic,
    contact_note:contactNote,
   });
   setNotice(out?.message||'Consultancy appointment requested. Track confirmation in Calls & Consultations.');
  }catch(err){setError((err as Error).message);}
  finally{setBusy(false);}
 }

 if(!booking?.booking_enabled)return <>{children}</>;

 const chosenPkg=booking.packages?.[packageIndex];
 const priceAmount=booking.is_free?0:(chosenPkg?chosenPkg.price:booking.fixed_price);
 const priceText=priceAmount===0?'Free Discovery Call':'₦'+Number(priceAmount).toLocaleString('en-NG');
 const currentDay=days.find(d=>d.date===selectedDay);

 return <>
  <div className="pob-consultancy-cta">
   <button type="button" className="detail-primary" onClick={openBooking}>
    {booking.is_free?'Book Free Consultancy':'Book Consultancy'}
   </button>
   <p className="detail-action-note">
    {booking.duration_mins} min session via {booking.method_label} · {priceText}
   </p>
  </div>

  <dialog ref={dialog} className="public-action-dialog pob-consult-modal" onClose={()=>setOpen(false)} aria-label="Book Consultancy">
   <button type="button" className="public-action-close" aria-label="Close" onClick={()=>setOpen(false)}>×</button>
   <h2>{booking.is_free?'Book Free Consultancy':'Book Consultancy'}</h2>
   <p className="pob-modal-sub">
    <strong>{priceText}</strong>{chosenPkg?' ('+chosenPkg.name+')':''} · {booking.duration_mins} mins via {booking.method_label}
   </p>
   {booking.requirements&&<div className="pob-req-callout">
    <strong>Consultant Preparation Note:</strong> {booking.requirements}
   </div>}

   {notice?<div className="pob-modal-success">
    <p role="status">{notice}</p>
    <p className="pob-muted">{booking.is_free?'Free discovery calls confirm automatically once the consultant accepts your selected slot.':'Once the consultant confirms your time slot, proceed to checkout within the reservation window to confirm your booking.'}</p>
    <a className="button primary" href="/workspace#consultations">Open Calls &amp; Consultations</a>
   </div>:<form onSubmit={submitBooking}>
    <fieldset disabled={busy}>
     <label>
      Your Time Zone
      <select value={tz} onChange={e=>{setTz(e.target.value);loadSlots(e.target.value);}}>
       {TIMEZONES.map(zone=><option key={zone} value={zone}>{zone}</option>)}
      </select>
     </label>

     {loadingSlots?<p role="status">Loading available dates and times…</p>
     :!days.length?<p role="alert">No open slots match right now. Try sending a Request a Call message to coordinate a time.</p>
     :<>
      <div className="pob-day-pills" role="group" aria-label="Available dates">
       {days.slice(0,10).map(d=><button key={d.date} type="button" className={'pob-slot-pill'+(selectedDay===d.date?' active':'')} onClick={()=>{setSelectedDay(d.date);setSelectedSlot(d.slots[0]?.utc_start||'');}}>{d.label}</button>)}
      </div>
      <div className="pob-time-pills" role="group" aria-label="Available times">
       {(currentDay?.slots||[]).map(sl=><button key={sl.utc_start} type="button" className={'pob-slot-pill'+(selectedSlot===sl.utc_start?' active':'')} onClick={()=>setSelectedSlot(sl.utc_start)}>{sl.label}</button>)}
      </div>
     </>}

     <label>
      What would you like to discuss? *
      <textarea required minLength={10} maxLength={4000} rows={3} value={topic} onChange={e=>setTopic(e.target.value)} placeholder="Describe your goals, current setup, or questions you want covered."/>
     </label>
     <label>
      Optional Private Contact Details (phone, WhatsApp, or preferred meeting handle)
      <input type="text" maxLength={240} value={contactNote} onChange={e=>setContactNote(e.target.value)} placeholder="Shared privately with this consultant only"/>
     </label>
     <button type="submit" className="button primary" disabled={!selectedSlot||loadingSlots}>{busy?'Submitting Booking…':'Confirm Appointment Request'}</button>
    </fieldset>
    {error&&<p role="alert">{error}</p>}
   </form>}
  </dialog>
 </>;
}
