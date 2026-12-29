'use client';
import VideoPortfolioEditor from './VideoPortfolioEditor';
import PortfolioLinksEditor from './PortfolioLinksEditor';
import ConsultancyGigEditor from './ConsultancyGigEditor';
import {useEffect,useRef,useState} from 'react';
import type {Session} from '@/lib/client';
import {api} from '@/lib/client';
import {selectPresentation} from '@/lib/select-values.mjs';
import {ActionForm,Heading,LoadState,mutate,navigateBackend} from './ScreenTools';
type Field={id:string;name?:string;type:string;value:any;required?:boolean;multiple?:boolean;accept?:string;taxonomy?:string;lookup?:string;selected_value?:string;attributes?:{type?:string};options?:{value:string;label:string}[];fields?:Field[];files?:any[]};
const statusNames:Record<string,string>={publish:'Published',pending:'Pending Review',pending_approve:'Pending Approval',pending_payment:'Pending Payment',draft:'Draft',preview:'Preview',expired:'Expired'};

import {getCachedEditor, setCachedEditor, invalidateEditorCache, prefetchEditorData} from '@/lib/editor-cache.mjs';

export function prefetchEditor(session: Session, kind: string, id: number): Promise<any> {
 return prefetchEditorData(api, session, kind, id);
}
export { invalidateEditorCache };

export default function Editor({session,kind,id}:{session:Session;kind:string;id:number}){
 const endpoint=kind==='profile'?'profile':['job','project'].includes(kind)?'employer-editor':'service-editor';
 const [initialData] = useState(()=>getCachedEditor(kind, id, session.user?.id));
 const pickedPlan=useRef(false);

 const [schema,setSchema]=useState<any>(initialData);
 const [model,setModel]=useState<any>(()=>{
  if(!initialData?.fields)return {};
  return Object.fromEntries(initialData.fields.map((f:Field)=>[f.id,f.type==='wp_freeio_file'?(f.files||[]).map((x:any)=>x.id):f.value]));
 });
 const [error,setError]=useState('');
 const [dirty,setDirty]=useState(false);
 const [choice,setChoice]=useState<any>(()=>({package:initialData?.package||'',product:initialData?.product||0}));
 const [plans,setPlans]=useState<boolean>(Boolean(initialData?.package_required));
 const [uploads,setUploads]=useState(0);
 const [cart,setCart]=useState(false);
 const label=kind[0].toUpperCase()+kind.slice(1);

 useEffect(()=>{
  let active=true;
  const c=new AbortController();
  setError('');
  api(endpoint+'?'+new URLSearchParams({kind,id:String(id)}),session.nonce!,c.signal).then(out=>{
   if(!active)return;
   setCachedEditor(kind,id,session.user?.id,out);
   setSchema(out);
   setDirty(currentDirty=>{
    if(!currentDirty){
     setModel(Object.fromEntries(out.fields.map((f:Field)=>[f.id,f.type==='wp_freeio_file'?(f.files||[]).map(x=>x.id):f.value])));
     if(!pickedPlan.current){setChoice({package:out.package||'',product:out.product||0});
     setPlans(out.package_required);}
    }
    return currentDirty;
   });
  }).catch(e=>{
   if(active&&e.name!=='AbortError'){
    if(!initialData)setError(e.message);
   }
  });
  return()=>{active=false;c.abort();};
 },[endpoint,kind,id,session.nonce,session.user?.id,initialData]);

 function set(path:string,value:any){setDirty(true);setModel((previous:any)=>{const next=structuredClone(previous),parts=path.split('.');let obj=next;for(const k of parts.slice(0,-1)){if(!obj[k]||typeof obj[k]!=='object')obj[k]={};obj=obj[k];}obj[parts.at(-1)!]=value;return next;});}
 const get=(path:string)=>path.split('.').reduce((o,k)=>o?.[k],model);

 if(error)return <section className="panel"><Heading title={kind==='profile'?'Edit Profile':'Submit '+label}/><LoadState error={error} loading={false}/></section>;
 if(!schema)return <section className="panel" aria-busy="true" aria-label={`Loading ${kind==='profile'?'profile':label+' editor'}`}><Heading title={kind==='profile'?'Edit Profile':'Submit '+label}/><div className="account-form" aria-hidden="true"><div style={{marginBottom:'20px'}}><div className="skeleton" style={{width:'100px',height:'12px',marginBottom:'8px'}}/><div className="skeleton" style={{width:'100%',height:'44px',borderRadius:'7px'}}/></div><div style={{marginBottom:'20px'}}><div className="skeleton" style={{width:'140px',height:'12px',marginBottom:'8px'}}/><div className="skeleton" style={{width:'100%',height:'44px',borderRadius:'7px'}}/></div><div style={{marginBottom:'20px'}}><div className="skeleton" style={{width:'110px',height:'12px',marginBottom:'8px'}}/><div className="skeleton" style={{width:'100%',height:'130px',borderRadius:'7px'}}/></div><div style={{marginBottom:'20px'}}><div className="skeleton" style={{width:'80px',height:'12px',marginBottom:'8px'}}/><div className="skeleton" style={{width:'100%',height:'44px',borderRadius:'7px'}}/></div><div className="skeleton" style={{width:'140px',height:'42px',borderRadius:'7px'}}/></div><p role="status" style={{fontSize:'11px',color:'var(--muted)',marginTop:'16px'}}>Loading form options…</p></section>;

 if(plans)return <><Heading title="Choose a package"/>{schema.packages.length>0&&<section className="panel"><h2>Your Packages</h2><form onSubmit={e=>{e.preventDefault();setChoice({package:Number(new FormData(e.currentTarget).get('package')),product:0});pickedPlan.current=true;setPlans(false);window.scrollTo(0,0);}}><div className="quota-options">{schema.packages.map((p:any,i:number)=><label key={p.id} className="quota-option"><input type="radio" name="package" value={p.id} defaultChecked={i===0} required/><span><strong>{p.title}</strong><small>{p.used} {p.used===1?kind:kind+'s'} posted{p.limit?' out of '+p.limit:''}{p.duration?', listed for '+p.duration+' days':''}, featured {kind}: {p.featured?'Yes':'No'}</small></span></label>)}</div><button className="button primary">Continue using quota</button></form></section>}<section className="plans-section"><h2>Packages</h2><div className="plans-grid">{schema.products.map((p:any)=><article key={p.id} className={'panel plan-card '+(p.featured?'featured-plan':'')}><div className="plan-price" dangerouslySetInnerHTML={{__html:p.price}}/><h3>{p.title}</h3><div className="plan-excerpt" dangerouslySetInnerHTML={{__html:p.excerpt||''}}/><div className="plan-description" dangerouslySetInnerHTML={{__html:p.description}}/><button className="button primary" onClick={()=>{setChoice({package:0,product:p.id});pickedPlan.current=true;setPlans(false);window.scrollTo(0,0);}}>Get Started</button></article>)}</div>{!schema.products.length&&<p>No plans are currently available.</p>}</section></>;

 return <><Heading title={kind==='profile'?'Edit Profile':schema.id?'Edit '+label:'Submit '+label}/>{schema.id&&kind!=='profile'?<p className="fine" role="status">Status: <strong>{statusNames[schema.status]||String(schema.status||'').replaceAll('_',' ')}</strong></p>:null}<section className="panel"><ActionForm label={kind==='profile'?'Save Profile':schema.id?'Save Changes':'Save & Preview'} submit={async()=>{if(uploads)throw new Error('Wait for uploads to finish before saving.');const out=await mutate('poblancer/v1/'+endpoint,session,{kind,id:schema.id,action:kind==='profile'?'save':'preview',revision:schema.revision,fields:model,...choice});setDirty(false);invalidateEditorCache(kind,schema.id||id,session.user?.id);invalidateEditorCache(kind,0,session.user?.id);if(out.id)invalidateEditorCache(kind,out.id,session.user?.id);setSchema({...schema,id:out.id,status:out.status,revision:out.revision||schema.revision});history.replaceState(null,'',kind==='profile'?'#profile':'#'+kind+'-editor/'+out.id);return out;}}>{(choice.package||choice.product)?<div className="selected-plan"><strong>{schema.packages.find((p:any)=>p.id===Number(choice.package))?.title||schema.products.find((p:any)=>p.id===Number(choice.product))?.title||'Selected package'}</strong>{(!schema.id||['draft','preview','expired'].includes(schema.status))&&<button className="text-button" type="button" onClick={()=>setPlans(true)}>Change package</button>}</div>:null}{schema.fields.map((f:Field)=><EditorField key={f.id} field={f} path={f.id} value={model[f.id]} get={get} set={set} session={session} uploading={n=>setUploads(v=>v+n)}/>)}{uploads>0&&<p role="status">Uploading files…</p>}</ActionForm>{['preview','expired','pending_payment'].includes(schema.status)&&<section className="service-confirm"><h2>Submit {label}</h2><p>{choice.product&&!choice.package?'Continue to checkout for your selected plan.':`Submit this saved ${kind} using your selected package quota.`}</p>{dirty||uploads?<p>Save your changes before submitting.</p>:<ActionForm label={choice.product&&!choice.package?'Continue to checkout':'Submit '+label} submit={async f=>{try{const out=await mutate('poblancer/v1/'+endpoint,session,{kind,id:schema.id,action:'publish',replace_cart:f.get('replace_cart')==='1'});invalidateEditorCache(kind,schema.id||id,session.user?.id);invalidateEditorCache(kind,0,session.user?.id);if(out.redirect)navigateBackend(out.redirect,session);else setSchema({...schema,status:out.status});return out;}catch(e){if((e as any).details?.confirm_cart)setCart(true);throw e;}}}>{cart&&<label className="check"><input type="checkbox" name="replace_cart" value="1"/> Replace existing cart items with this {kind} package</label>}</ActionForm>}</section>}</section>{!schema.id&&kind==='service'&&<section className="panel"><h2>Video Portfolio Gallery</h2><p>Present your previous video jobs by adding links to videos hosted on YouTube, Vimeo, Instagram, or Facebook. Each video will appear in your gig gallery so clients can preview your work inside our player.</p><p>Save &amp; Preview this service first. The video fields will then appear here and save against this service.</p></section>}{!schema.id&&kind==='service'&&<section className="panel"><h2>Consultancy Booking Options</h2><p>Want clients to book scheduled appointments on this service? Click Save &amp; Preview first to enable consultancy duration, meeting method, and available weekly time slots.</p></section>}{!!schema.id&&kind==='service'&&<ConsultancyGigEditor id={schema.id} session={session} disabled={dirty||uploads>0}/>}{!!schema.id&&kind==='profile'&&schema.role==='freelancer'&&<PortfolioLinksEditor id={schema.id} session={session} disabled={dirty||uploads>0} onSaved={async()=>{invalidateEditorCache(kind,schema.id,session.user?.id);const current=await api(endpoint+'?'+new URLSearchParams({kind,id:String(schema.id)}),session.nonce!);setSchema((previous:any)=>({...previous,revision:current.revision}));}}/>}{!!schema.id&&(kind==='service'||(kind==='profile'&&schema.role==='freelancer'))&&<VideoPortfolioEditor id={schema.id} session={session} disabled={dirty||uploads>0} onSaved={async()=>{invalidateEditorCache(kind,schema.id,session.user?.id);const current=await api(endpoint+'?'+new URLSearchParams({kind,id:String(schema.id)}),session.nonce!);setSchema((previous:any)=>({...previous,revision:current.revision}));}}/>}</>;
}
type FieldProps={field:Field;path:string;value:any;get:(path:string)=>any;set:(path:string,value:any)=>void;session:Session;uploading:(n:number)=>void};
function EditorField({field:f,path,value,get,set,session,uploading}:FieldProps){
 const name=f.name||f.id.replace(/^_(service|freelancer|employer)_/,'').replaceAll('_',' '),v=value??'';
 const [options,setOptions]=useState(f.options||[]),[query,setQuery]=useState(''),[status,setStatus]=useState(''),[busy,setBusy]=useState(false),[files,setFiles]=useState(f.files||[]),[optionPage,setOptionPage]=useState(1),[optionPages,setOptionPages]=useState(1);const textarea=useRef<HTMLTextAreaElement>(null),map=useRef<HTMLDivElement>(null);
 useEffect(()=>{setFiles(Array.isArray(f.files)?f.files:[]);},[f.files]);
 async function findOptions(page=1){setBusy(true);try{const out=await api(f.lookup==='addons'?'addons?'+new URLSearchParams({search:query,page:String(page)}):'editor-terms?'+new URLSearchParams({taxonomy:f.taxonomy!,search:query}),session.nonce!);const found=f.lookup==='addons'?out.rows.map((row:any)=>({value:String(row.id),label:row.title})):out;setOptions([...new Map([...options.filter(o=>(Array.isArray(v)?v.map(String):[String(v)]).includes(String(o.value))),...found].map(o=>[o.value,o])).values()]);setOptionPage(page);setOptionPages(f.lookup==='addons'?Math.max(1,out.pages):1);setStatus(f.lookup==='addons'?out.total+' matches. Page '+page+' of '+Math.max(1,out.pages):out.length===60?'60 matches. Refine your search for more specific results.':out.length+' matches');}catch(e){setStatus((e as Error).message);}finally{setBusy(false);}}
 if(f.type==='hidden')return null;
 if(f.type==='title')return <h2 className="editor-section">{name}</h2>;
 if(f.type==='group')return <section className="editor-group"><h3>{name}</h3>{(Array.isArray(v)?v:[]).map((row:any,i:number)=><fieldset key={i}><legend>{name} {i+1}</legend>{f.fields?.map(child=><EditorField key={child.id} field={child} path={path+'.'+i+'.'+child.id} value={row[child.id]} get={get} set={set} session={session} uploading={uploading}/>)}<button className="button" type="button" onClick={()=>set(path,v.filter((_:any,j:number)=>i!==j))}>Remove</button><button className="button" type="button" disabled={i===0} onClick={()=>{const next=[...v];[next[i-1],next[i]]=[next[i],next[i-1]];set(path,next);}}>Move up</button></fieldset>)}<button className="button" type="button" onClick={()=>set(path,[...(Array.isArray(v)?v:[]),{}])}>Add {name}</button></section>;
 if(f.type==='pw_map')return <fieldset><legend>{name}</legend><p>Enter coordinates or choose a point on the map.</p><button type="button" className="button" disabled={busy} onClick={async()=>{setBusy(true);try{const modulePath='/legacy/map-picker.js?v=20261031';const module=await import(/* webpackIgnore: true */ modulePath);await module.openMap(map.current,session.home,get(path),(point:any)=>set(path,point));setBusy(false);}catch(e){setStatus((e as Error).message);setBusy(false);}}}>Choose on map</button><div ref={map} hidden/><p role="status">{status}</p>{['latitude','longitude'].map(k=><label key={k}>{k==='latitude'?'Latitude':'Longitude'}<input type="number" step="any" min={k==='latitude'?-90:-180} max={k==='latitude'?90:180} value={v[k]??''} onChange={e=>set(path+'.'+k,e.target.value)}/></label>)}</fieldset>;
 if(f.type==='wp_freeio_file'){
  const activeIds=(Array.isArray(v)?v:[]).map(Number);
  const activeFiles=files.filter(file=>activeIds.includes(Number(file.id)));
  const isImageField=/featured_image|avatar|logo|gallery/i.test(path);
  const triggerLabel=busy?'Uploading…':(f.multiple?'Add Files':activeFiles.length>0?(isImageField?'Change Image':'Replace File'):(isImageField?'Upload Image':'Choose File'));
  return <div className="file-field">
   <span className="file-field-title">{name}</span>
   {activeFiles.length>0&&<ul className="editor-file-list">{activeFiles.map(file=>{
    const showPreview=isImageField||/\.(jpe?g|png|gif|webp)(\?|$)/i.test(String(file.url||''));
    return <li key={file.id} className="editor-file-item">
     {showPreview&&file.url&&<img className="editor-file-thumb" src={file.url} alt={name}/>}
     <a href={file.url} target="_blank" rel="noopener noreferrer">{String(file.name||'Uploaded file').replaceAll('&#215;','×')}</a>
     <button className="text-button" type="button" disabled={busy} onClick={()=>{const next=files.filter(x=>x.id!==file.id);setFiles(next);set(path,next.map(x=>x.id));}}>Remove</button>
    </li>;
   })}</ul>}
   <label className="button editor-upload-trigger">
    <span>{triggerLabel}</span>
    <input type="file" hidden multiple={f.multiple} accept={/gallery/i.test(path)?'image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp':(f.accept||'')} disabled={busy} onChange={async e=>{const selected=Array.from(e.target.files||[]);if(!selected.length)return;setBusy(true);uploading(1);let next=f.multiple?[...files]:[];try{for(const file of selected){if(/gallery/i.test(path)&&(!/\.(jpe?g|png|webp)$/i.test(file.name)||!['image/jpeg','image/png','image/webp'].includes(file.type)))throw new Error('Choose a JPEG, JPG, PNG or WebP image.');setStatus('Uploading '+file.name+'…');const body=new FormData();body.append('file',file);const out=await mutate('wp/v2/media',session,body);next=[...next,{id:out.id,url:out.source_url,name:file.name}];setFiles(next);set(path,next.map(x=>x.id));}setStatus('Uploaded. Remember to save your changes below.');}catch(e){setStatus((e as Error).message);}finally{setBusy(false);uploading(-1);e.target.value='';}}}/>
   </label>
   {/gallery/i.test(path)&&<p>Upload images of your previous work. Accepted formats: JPEG, JPG, PNG, and WebP.</p>}
   <p role="status">{status}</p>
  </div>;
 }
 const select=selectPresentation(v,options,Boolean(f.multiple),f.selected_value);
 if(f.options&&f.type!=='wysiwyg')return <div>{(f.taxonomy||f.lookup)&&<><label>Find {name}<input type="search" value={query} onChange={e=>{setQuery(e.target.value);setOptionPage(1);setOptionPages(1);}} placeholder={f.lookup==='addons'?'Search your add-ons':'Type a place or category name'}/></label><button type="button" className="button" disabled={busy} onClick={()=>findOptions()}>Find options</button>{f.lookup==='addons'&&optionPages>1&&<div className="listing-toolbar"><button type="button" className="button" disabled={busy||optionPage<=1} onClick={()=>findOptions(optionPage-1)}>Previous options</button><button type="button" className="button" disabled={busy||optionPage>=optionPages} onClick={()=>findOptions(optionPage+1)}>Next options</button></div>}<p role="status">{status}</p></>}<label>{name}<select multiple={f.multiple} required={f.required} value={select.value} onChange={e=>set(path,f.multiple?Array.from(e.target.selectedOptions,o=>o.value):e.target.value)}>{!f.multiple&&<option value="">Select</option>}{select.options.map((o:{value:string;label:string})=><option key={o.value} value={o.value}>{o.label}</option>)}</select></label></div>;
 if(['textarea','wysiwyg','textarea_small'].includes(f.type))return <label>{name}{f.type==='wysiwyg'&&<span className="format-toolbar" role="group" aria-label={name+' formatting'}>{[['strong','Bold'],['em','Italic'],['p','Paragraph'],['ul','List']].map(([tag,title])=><button key={tag} type="button" className="button" aria-label={title} onClick={()=>{const el=textarea.current;if(!el)return;const selected=el.value.slice(el.selectionStart,el.selectionEnd)||'Text';const replacement=tag==='ul'?'<ul><li>'+selected+'</li></ul>':'<'+tag+'>'+selected+'</'+tag+'>';set(path,el.value.slice(0,el.selectionStart)+replacement+el.value.slice(el.selectionEnd));el.focus();}}>{title}</button>)}</span>}<textarea ref={textarea} aria-label={name} required={f.required} rows={f.type==='wysiwyg'?10:4} value={String(v)} onChange={e=>set(path,e.target.value)}/>{f.type==='wysiwyg'&&<small>Select text and use the formatting buttons, or edit HTML directly.</small>}</label>;
 const type=f.type==='wpfi_datepicker'?'date':f.attributes?.type||(/price/.test(f.id)?'number':'text');return <label>{name}<input type={type} value={String(v)} required={f.required} min={type==='number'?0:undefined} step={type==='number'?'any':undefined} onChange={e=>set(path,e.target.value)}/></label>;
}
