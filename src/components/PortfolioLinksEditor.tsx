'use client';
import {useCallback,useEffect,useState} from 'react';
import {api,sessionNonce,type Session} from '@/lib/client';
import {mutate} from './ScreenTools';

export type PortfolioLink={title:string;url:string};

export default function PortfolioLinksEditor({id,session,disabled,onSaved}:{id:number;session:Session;disabled:boolean;onSaved:()=>Promise<void>}){
 const [rows,setRows]=useState<PortfolioLink[]>([]);
 const [revision,setRevision]=useState('');
 const [vetted,setVetted]=useState(false);
 const [busy,setBusy]=useState(false);
 const [error,setError]=useState('');
 const [status,setStatus]=useState('');

 const load=useCallback(async()=>{
  setError('');
  try{
   const d=await api('portfolio-links?id='+id+'&context=edit',sessionNonce(session));
   setRevision(d.revision);
   setVetted(Boolean(d.vetted));
   setRows(Array.isArray(d.items)&&d.items.length?d.items:[{title:'',url:''}]);
  }catch(e){
   setError((e as Error).message);
  }
 },[id,session]);

 useEffect(()=>{void load();},[load]);

 function update(index:number,patch:Partial<PortfolioLink>){
  setRows(prev=>prev.map((item,i)=>i===index?{...item,...patch}:item));
 }

 async function handleSave(e:React.FormEvent){
  e.preventDefault();
  if(busy||disabled)return;
  setBusy(true);
  setError('');
  setStatus('');
  try{
   const cleaned=rows
    .map(r=>({title:r.title.trim(),url:r.url.trim()}))
    .filter(r=>r.title!==''||r.url!=='');
   const result=await mutate('poblancer/v1/portfolio-links',session,{id,revision,items:cleaned});
   setRevision(result.revision);
   setVetted(Boolean(result.vetted));
   setRows(Array.isArray(result.items)&&result.items.length?result.items:[{title:'',url:''}]);
   await onSaved();
   setStatus(result.message||'Portfolio and work review links saved for internal review.');
  }catch(err){
   setError((err as Error).message);
  }finally{
   setBusy(false);
  }
 }

 return <section id="portfolio-links" className="panel portfolio-editor">
  <h2>Portfolio, Past Jobs &amp; Work Review Links</h2>
  <p>Submit up to 12 links to your completed jobs, live projects, or social media pages. YouTube, Instagram, and Facebook video links automatically populate your Video Portfolio Gallery carousel, while uploaded CVs and non-social links remain hidden until approved by our Quality Assurance team (who may contact you regarding your submission).</p>
  <p className="fine"><strong>Important policy:</strong> Every freelancer on POBlancer, especially POB Internally Trained Freelancers and POB Experienced Freelancers, is required to submit past jobs or social pages for internal verification. Non-video social profile pages stay internal and are never displayed publicly. Do not include personal contact details (emails, phone numbers, WhatsApp links, or direct contact links) inside your CV or portfolio links, as violations may lead to temporary account suspension.</p>
  {revision&&<p className="fine">QA status: <strong>{vetted?'Approved for public display (non-social links only)':'Pending internal QA review'}</strong></p>}

  {error&&<p className="alert" role="alert">{error} <button className="text-button" type="button" onClick={()=>void load()}>Reload links</button></p>}
  {!revision&&!error&&<p role="status">Loading portfolio links…</p>}

  {revision&&<form onSubmit={handleSave}>
   <fieldset disabled={busy||disabled}>
    <legend className="home-visually-hidden">Portfolio and work review links</legend>
    {rows.map((r,i)=><div className="portfolio-edit-row" key={i}>
     <h3>Work or Social Link {i+1}</h3>
     <label>Label or Platform
      <input type="text" value={r.title} maxLength={100} placeholder="e.g. Past Client Project, Behance Work, Instagram Page" onChange={e=>update(i,{title:e.target.value})}/>
     </label>
     <label>Link URL (No personal phone, email, or WhatsApp contact links)
      <input type="url" value={r.url} maxLength={500} placeholder="https://…" onChange={e=>update(i,{url:e.target.value})}/>
     </label>
     <div className="listing-toolbar">
      <button type="button" className="button" onClick={()=>setRows(rows.length>1?rows.filter((_,n)=>n!==i):[{title:'',url:''}])}>Remove link</button>
      <button type="button" className="button" disabled={i===0} onClick={()=>{const next=[...rows];[next[i-1],next[i]]=[next[i],next[i-1]];setRows(next);}}>Move up</button>
     </div>
    </div>)}
    <div className="listing-toolbar">
     <button type="button" className="button" disabled={rows.length>=12} onClick={()=>setRows([...rows,{title:'',url:''}])}>Add Another Link</button>
     <button type="submit" className="button primary">{busy?'Saving…':'Submit Links for QA Review'}</button>
    </div>
   </fieldset>
  </form>}

  {disabled&&<p className="fine">Save your profile changes above before updating portfolio links.</p>}
  {status&&<p className="notice" role="status">{status}</p>}
 </section>;
}
