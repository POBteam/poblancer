'use client';
import {useEffect,useState} from 'react';
import {api,type Session} from '../lib/client';
import {mutate} from './ScreenTools';

type WindowItem={start:string;end:string};
type Weekly=Record<string,WindowItem[]>;
type GigConfig={
 service_id:number;
 booking_enabled:boolean;
 is_free:boolean;
 duration_mins:number;
 meeting_method:string;
 min_notice_hours:number;
 timezone:string;
 requirements:string;
 weekly:Weekly;
};

const DAYS:[string,string][]=[['mon','Monday'],['tue','Tuesday'],['wed','Wednesday'],['thu','Thursday'],['fri','Friday'],['sat','Saturday'],['sun','Sunday']];

export default function ConsultancyGigEditor({id,session,disabled=false}:{id:number;session:Session;disabled?:boolean}){
 const [cfg,setCfg]=useState<GigConfig|null>(null),[methods,setMethods]=useState<Record<string,string>>({}),[timezones,setTimezones]=useState<string[]>(['Africa/Lagos']),[loading,setLoading]=useState(true),[saving,setSaving]=useState(false),[msg,setMsg]=useState(''),[err,setErr]=useState('');

 useEffect(()=>{
  let active=true;
  if(!id||!session?.nonce)return;
  setLoading(true);
  api('consultancy/gig?id='+id,session.nonce).then((out:any)=>{
   if(!active)return;
   if(out?.config)setCfg(out.config);
   if(out?.methods)setMethods(out.methods);
   if(Array.isArray(out?.timezones))setTimezones(out.timezones);
  }).catch((e:Error)=>{if(active)setErr(e.message);}).finally(()=>{if(active)setLoading(false);});
  return()=>{active=false;};
 },[id,session?.nonce]);

 function toggleDay(day:string,enabled:boolean){
  setCfg(cur=>cur?({...cur,weekly:{...cur.weekly,[day]:enabled?(cur.weekly[day]?.length?cur.weekly[day]:[{start:'09:00',end:'17:00'}]):[]}}):cur);
 }

 function updateWindow(day:string,field:'start'|'end',val:string){
  setCfg(cur=>{
   if(!cur)return cur;
   const first=cur.weekly[day]?.[0]||{start:'09:00',end:'17:00'};
   return {...cur,weekly:{...cur.weekly,[day]:[{...first,[field]:val}]}};
  });
 }

 async function saveConfig(){
  if(!cfg)return;
  setSaving(true);setMsg('');setErr('');
  try{
   const out=await mutate('poblancer/v1/consultancy/gig',session,cfg);
   if(out?.config)setCfg(out.config);
   setMsg(out?.message||'Consultancy booking settings saved.');
  }catch(e){setErr((e as Error).message);}
  finally{setSaving(false);}
 }

 if(loading)return <section className="panel pob-consult-editor"><p role="status">Loading consultancy booking settings…</p></section>;
 if(!cfg)return null;

 return <section className="panel pob-consult-editor" aria-labelledby="consult-gig-heading">
  <div className="panel-head">
   <div>
    <p className="eyebrow">Consultancy Booking</p>
    <h2 id="consult-gig-heading">Appointment &amp; Consultation Settings</h2>
   </div>
   <label className="pob-toggle-pill">
    <input type="checkbox" checked={cfg.booking_enabled} onChange={e=>setCfg({...cfg,booking_enabled:e.target.checked})}/>
    <span>{cfg.booking_enabled?'Booking enabled':'Enable consultancy booking'}</span>
   </label>
  </div>
  <p className="pob-muted">Enable this on consultancy services to replace the standard Buy action with <strong>Book Consultancy</strong> and live appointment scheduling. Ordinary service gigs stay standard.</p>

  {cfg.booking_enabled&&<div className="pob-consult-fields">
   <label className="pob-checkbox-row">
    <input type="checkbox" checked={cfg.is_free} onChange={e=>setCfg({...cfg,is_free:e.target.checked})}/>
    <span>Offer as a <strong>Free Introductory / Discovery Call</strong> (confirms once both sides agree, without checkout)</span>
   </label>

   <div className="pob-grid-2">
    <label>
     Consultation Duration
     <select value={cfg.duration_mins} onChange={e=>setCfg({...cfg,duration_mins:Number(e.target.value)})}>
      {[15,30,45,60,90,120].map(m=><option key={m} value={m}>{m} minutes</option>)}
     </select>
    </label>
    <label>
     Meeting Method
     <select value={cfg.meeting_method} onChange={e=>setCfg({...cfg,meeting_method:e.target.value})}>
      {Object.entries(methods).map(([k,v])=><option key={k} value={k}>{v}</option>)}
     </select>
    </label>
    <label>
     Minimum Booking Notice
     <select value={cfg.min_notice_hours} onChange={e=>setCfg({...cfg,min_notice_hours:Number(e.target.value)})}>
      {[0,2,6,12,24,48,72].map(h=><option key={h} value={h}>{h===0?'No minimum notice':h+' hours in advance'}</option>)}
     </select>
    </label>
    <label>
     Schedule Time Zone
     <select value={cfg.timezone} onChange={e=>setCfg({...cfg,timezone:e.target.value})}>
      {timezones.map(tz=><option key={tz} value={tz}>{tz}</option>)}
     </select>
    </label>
   </div>

   <label>
    Consultation Preparation Requirements (shown to buyers before booking)
    <textarea rows={3} maxLength={2000} value={cfg.requirements} onChange={e=>setCfg({...cfg,requirements:e.target.value})} placeholder="Share agenda topics, links, analytics access, or brief questions customers should prepare before your session."/>
   </label>

   <div className="pob-weekly-box">
    <strong>Available Days &amp; Hours ({cfg.timezone})</strong>
    <div className="pob-weekly-grid">
     {DAYS.map(([key,label])=>{
      const win=cfg.weekly[key]?.[0];
      const active=Boolean(win);
      return <div className="pob-weekly-row" key={key}>
       <label className="pob-day-check">
        <input type="checkbox" checked={active} onChange={e=>toggleDay(key,e.target.checked)}/>
        <span>{label}</span>
       </label>
       {active?<div className="pob-day-times">
        <input type="time" value={win.start} aria-label={label+' start time'} onChange={e=>updateWindow(key,'start',e.target.value)}/>
        <span>to</span>
        <input type="time" value={win.end} aria-label={label+' end time'} onChange={e=>updateWindow(key,'end',e.target.value)}/>
       </div>:<span className="pob-day-off">Unavailable</span>}
      </div>;
     })}
    </div>
   </div>
  </div>}

  <div className="editor-actions">
   <button type="button" className="button primary" disabled={saving||disabled} onClick={saveConfig}>
    {saving?'Saving Consultancy Settings…':'Save Consultancy Settings'}
   </button>
  </div>
  {msg&&<p className="pob-success" role="status">{msg}</p>}
  {err&&<p className="pob-error" role="alert">{err}</p>}
 </section>;
}
