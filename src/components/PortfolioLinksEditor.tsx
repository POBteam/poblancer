'use client';
import {useCallback,useEffect,useState} from 'react';
import {api,upload,sessionNonce,type Session} from '@/lib/client';
import PortfolioReminder from './PortfolioReminder';
import {mutate} from './ScreenTools';

export type PortfolioLink={title:string;url:string};

export default function PortfolioLinksEditor({id,session,disabled,onSaved}:{id:number;session:Session;disabled:boolean;onSaved:()=>Promise<void>}){
 const [rows,setRows]=useState<PortfolioLink[]>([]);
 const [revision,setRevision]=useState('');
 const [submitted,setSubmitted]=useState(false);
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
   setSubmitted(Boolean(d.items?.length));
   setRows(Array.isArray(d.items)&&d.items.length?d.items:[{title:'',url:''}]);
  }catch(e){
   setError((e as Error).message);
  }
 },[id,session.nonce]);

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
   setSubmitted(Boolean(result.items?.length));
   setRows(Array.isArray(result.items)&&result.items.length?result.items:[{title:'',url:''}]);
   await onSaved();
   setStatus(result.message||'Portfolio and work review links saved.');
  }catch(err){
   setError((err as Error).message);
  }finally{
   setBusy(false);
  }
 }

 return <section id="portfolio-links" tabIndex={-1} aria-label="Portfolio for QA review" className="panel portfolio-editor">
  {revision&&!vetted&&<PortfolioReminder submitted={submitted}/>}
  <h2>Portfolio for QA review</h2>
  <p>Where can we see your past work? Add up to 12 samples. For each one, paste a link to your website, a Canva view link, a Behance project or your Instagram page. You can also upload a document or image instead.</p>
  <div role="note" style={{background:'#eef3ff',padding:16,borderLeft:'4px solid #000F8F',borderRadius:8,color:'#000B4F'}}>
   <strong>Important policy:</strong> Every freelancer on POBlancer, especially POB Internally Trained Freelancers and POB Experienced Freelancers, is required to submit past jobs or social pages for internal verification. Non-video social profile pages stay internal and are never displayed publicly. Do not include personal contact details (emails, phone numbers, WhatsApp links, or direct contact links) inside your CV or portfolio links, as violations may lead to temporary account suspension.
   {revision&&<div style={{color:'#000B4F',marginTop:10}}>QA status: <strong>{vetted?'Approved':'Pending internal QA review'}</strong></div>}
  </div>
  <p>Quality Assurance reviews these samples before publication. To show a video on your gigs, use the Video Portfolio Gallery below.</p>
  {error&&<p className="alert" role="alert">{error} <button className="text-button" type="button" onClick={()=>void load()}>Reload links</button></p>}
  {!revision&&!error&&<p role="status">Loading portfolio links…</p>}

  {revision&&<form onSubmit={handleSave}>
   <fieldset disabled={busy||disabled}>
    <legend className="home-visually-hidden">Portfolio and work review links</legend>
    {rows.map((r,i)=><div className="portfolio-edit-row" key={i}>
     <h3>Work sample {i+1}</h3>
     <label>Platform or sample name
      <input type="text" value={r.title} maxLength={100} placeholder="e.g. Past Client Project, Behance Work, Instagram Page" onChange={e=>update(i,{title:e.target.value})}/>
     </label>
     <label>Link to your work or social page
      <input type="url" value={r.url} maxLength={500} placeholder="https://…" onChange={e=>update(i,{url:e.target.value})}/>
     </label>
     {!r.url&&<label>Or upload a work sample (PDF, JPG, PNG or WebP, up to 5 MB)
      <input type="file" accept="application/pdf,image/jpeg,image/png,image/webp" onChange={async e=>{
       const file=e.target.files?.[0];e.target.value='';if(!file)return;
       setError('');setStatus('');
       if(!['application/pdf','image/jpeg','image/png','image/webp'].includes(file.type)||file.size>5242880){setError('Choose a PDF, JPG, PNG or WebP up to 5 MB.');return;}
       setBusy(true);
       try{const media=await upload(file,session);if(!media.source_url)throw new Error('No file link returned.');
        update(i,{url:media.source_url,title:r.title.trim()||file.name.slice(0,100)});setStatus('File uploaded. Submit your work samples for QA review to finish.');
       }catch(err){setError((err as Error).message);}finally{setBusy(false);}
      }}/>
      <small>Uploads have a direct file link. Only upload work you have permission to share.</small>
     </label>}
     <div className="listing-toolbar">
      <button type="button" className="button" onClick={()=>setRows(rows.length>1?rows.filter((_,n)=>n!==i):[{title:'',url:''}])}>Remove sample</button>
      <button type="button" className="button" disabled={i===0} onClick={()=>{const next=[...rows];[next[i-1],next[i]]=[next[i],next[i-1]];setRows(next);}}>Move up</button>
     </div>
    </div>)}
    <div className="listing-toolbar">
     <button type="button" className="button" disabled={rows.length>=12} onClick={()=>setRows([...rows,{title:'',url:''}])}>Add another sample</button>
     <button type="submit" className="button primary">{busy?'Saving…':'Submit work samples for QA review'}</button>
    </div>
   </fieldset>
  </form>}

  {disabled&&<p className="fine">Save your profile changes above before updating portfolio links.</p>}
  {status&&<p className="notice" role="status">{status}</p>}
 </section>;
}
