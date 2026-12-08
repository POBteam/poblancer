'use client';
import {useCallback,useEffect,useState} from 'react';
import {api,sessionNonce,type Session} from '@/lib/client';
import {mutate} from './ScreenTools';
import {invalidateEditorCache} from '@/lib/editor-cache.mjs';

type TermOption={value:string;label:string};
type MediaFile={id:number;url:string;name:string};
type PortfolioLink={title:string;url:string};

interface OnboardingData{
 role:'freelancer'|'employer';
 profile_id:number;
 freelancer_type?:string;
 is_pob_freelancer?:boolean;
 status?:{
  required:boolean;
  listings_count?:number;
  has_picture?:boolean;
 };
 values:{
  featured_image:MediaFile|null;
  title:string;
  phone:string;
  job_title?:string;
  tagline?:string;
  website?:string;
  company_size?:string;
  address:string;
  min_rate?:string;
  max_rate?:string;
  english_level?:string;
  description:string;
  category:string;
  location:string;
  cv_files?:MediaFile[];
  portfolio_links?:PortfolioLink[];
 };
 options:{
  categories:TermOption[];
  locations:TermOption[];
  english_levels?:string[];
  project_categories?:TermOption[];
  job_categories?:TermOption[];
 };
}

function padThreeLinks(links?:PortfolioLink[]):PortfolioLink[]{
 const base=Array.isArray(links)?links.slice(0,3).map(l=>({title:l.title||'',url:l.url||''})):[];
 while(base.length<3)base.push({title:'',url:''});
 return base;
}

function normalizeAndValidateLinks(rows:PortfolioLink[]):{ok:true;items:PortfolioLink[]}|{ok:false;error:string}{
 const items:PortfolioLink[]=[];
 for(let i=0;i<rows.length;i++){
  const title=rows[i].title.trim();
  let url=rows[i].url.trim();
  if(!title&&!url)continue;
  if(!url)return{ok:false,error:`Please enter a valid URL for Portfolio Link ${i+1} or clear its label.`};
  if(!/^https?:\/\//i.test(url))url='https://'+url;
  try{
   const parsed=new URL(url);
   if(!['http:','https:'].includes(parsed.protocol)||!parsed.hostname.includes('.')){
    return{ok:false,error:`Portfolio Link ${i+1} must be a valid website or social URL (e.g. https://...).`};
   }
  }catch{
   return{ok:false,error:`Portfolio Link ${i+1} must be a valid website or social URL.`};
  }
  items.push({title,url});
 }
 return{ok:true,items};
}

export default function OnboardingModal({
 session,
 role,
 justVerified=false,
 onCompleted,
 onLogout,
}:{
 session:Session;
 role:'freelancer'|'employer';
 justVerified?:boolean;
 onCompleted:()=>Promise<void>|void;
 onLogout?:()=>void;
}){
 const [data,setData]=useState<OnboardingData|null>(null);
 const [loadError,setLoadError]=useState('');
 const [step,setStep]=useState<1|2|3>(1);
 const [error,setError]=useState('');
 const [busy,setBusy]=useState(false);
 const [uploadingMedia,setUploadingMedia]=useState(false);

 // Shared fields
 const [featuredImage,setFeaturedImage]=useState<MediaFile|null>(null);
 const [title,setTitle]=useState('');
 const [phone,setPhone]=useState('');
 const [category,setCategory]=useState('');
 const [locationId,setLocationId]=useState('');
 const [address,setAddress]=useState('');
 const [description,setDescription]=useState('');

 // Freelancer fields
 const [cvFiles,setCvFiles]=useState<MediaFile[]>([]);
 const [portfolioLinks,setPortfolioLinks]=useState<PortfolioLink[]>([{title:'',url:''},{title:'',url:''},{title:'',url:''}]);
 const [nudgeShown,setNudgeShown]=useState(false);
 const [jobTitle,setJobTitle]=useState('');
 const [minRate,setMinRate]=useState('');
 const [maxRate,setMaxRate]=useState('');
 const [englishLevel,setEnglishLevel]=useState('');

 // Employer fields
 const [tagline,setTagline]=useState('');
 const [website,setWebsite]=useState('');
 const [companySize,setCompanySize]=useState('');
 const [includeListing,setIncludeListing]=useState(false);
 const [listingKind,setListingKind]=useState<'project'|'job'>('project');
 const [listingTitle,setListingTitle]=useState('');
 const [listingCategory,setListingCategory]=useState('');
 const [listingBudget,setListingBudget]=useState('');
 const [listingDescription,setListingDescription]=useState('');

 const load=useCallback(async()=>{
  setLoadError('');
  try{
   const res:OnboardingData=await api('onboarding',sessionNonce(session));
   setData(res);
   const v=res.values;
   setFeaturedImage(v.featured_image||null);
   setTitle(v.title||'');
   setPhone(v.phone||'');
   setCategory(v.category||'');
   setLocationId(v.location||'');
   setAddress(v.address||'');
   setDescription(v.description||'');
   if(res.role==='freelancer'){
    setCvFiles(Array.isArray(v.cv_files)?v.cv_files:[]);
    setPortfolioLinks(padThreeLinks(v.portfolio_links));
    setJobTitle(v.job_title||'');
    setMinRate(v.min_rate||'');
    setMaxRate(v.max_rate||'');
    setEnglishLevel(v.english_level||'');
   }else{
    setTagline(v.tagline||'');
    setWebsite(v.website||'');
    setCompanySize(v.company_size||'');
    if(!v.website&&!res.status?.listings_count){
     setIncludeListing(true);
    }
   }
  }catch(e){
   setLoadError((e as Error).message||'Unable to load your onboarding checklist.');
  }
 },[session]);

 useEffect(()=>{void load();},[load]);

 async function uploadImage(file:File){
  if(file.size>8*1024*1024){setError('Please choose an image smaller than 8 MB.');return;}
  if(!/^image\/(jpeg|png|gif|webp)$/i.test(file.type)&&!/\.(jpe?g|png|gif|webp)$/i.test(file.name)){
   setError('Upload a JPG, PNG, GIF, or WebP image for your profile photo.');
   return;
  }
  setUploadingMedia(true);
  setError('');
  try{
   const body=new FormData();
   body.append('file',file);
   const uploaded=await mutate('wp/v2/media',session,body);
   setFeaturedImage({id:uploaded.id,url:uploaded.source_url,name:file.name});
  }catch(err){
   setError((err as Error).message||'Image upload failed. Please try another file.');
  }finally{
   setUploadingMedia(false);
  }
 }

 async function uploadCvFiles(files:FileList){
  const list=Array.from(files);
  if(!list.length)return;
  if(cvFiles.length+list.length>5){setError('You can attach up to 5 CV or portfolio documents.');return;}
  setUploadingMedia(true);
  setError('');
  try{
   const added:MediaFile[]=[];
   for(const file of list){
    if(file.size>10*1024*1024)throw new Error(`${file.name} exceeds 10 MB.`);
    const body=new FormData();
    body.append('file',file);
    const uploaded=await mutate('wp/v2/media',session,body);
    added.push({id:uploaded.id,url:uploaded.source_url,name:file.name});
   }
   setCvFiles(prev=>[...prev,...added]);
   setNudgeShown(false);
  }catch(err){
   setError((err as Error).message||'CV upload failed. Please use PDF, DOC, DOCX, JPG, PNG, or WebP.');
  }finally{
   setUploadingMedia(false);
  }
 }

 const activeRole=data?.role||role;
 const stepLabels=activeRole==='freelancer'
  ?['CV & Portfolio','Profile Picture','Complete Profile']
  :['Profile Picture','Company Profile','Website or Brief'];

 function goStep2(){
  setError('');
  if(activeRole==='freelancer'){
   const linkCheck=normalizeAndValidateLinks(portfolioLinks);
   if(!linkCheck.ok){setError(linkCheck.error);return;}
   if(cvFiles.length===0&&linkCheck.items.length===0&&!nudgeShown){
    setNudgeShown(true);
    return;
   }
   setStep(2);
   return;
  }
  // Employer Step 1 -> Step 2 requires Profile Picture
  if(!featuredImage?.id){
   setError('Please upload your company logo or profile picture before continuing.');
   return;
  }
  setStep(2);
 }

 function goStep3(){
  setError('');
  if(activeRole==='freelancer'){
   if(!featuredImage?.id){
    setError('A profile picture is required before completing your freelancer setup.');
    return;
   }
   setStep(3);
   return;
  }
  // Employer Step 2 -> Step 3 requires core company fields
  if(!title.trim()||!phone.trim()||!tagline.trim()||!category||!description.trim()){
   setError('Please complete your company name, phone number, tagline, category, and description.');
   return;
  }
  setStep(3);
 }

 async function handleFinish(e:React.FormEvent){
  e.preventDefault();
  if(busy||uploadingMedia)return;
  setError('');

  if(!featuredImage?.id){
   setError('Please upload your profile picture.');
   setStep(activeRole==='freelancer'?2:1);
   return;
  }
  if(!title.trim()||!phone.trim()||!category||!description.trim()){
   setError('Please complete all required profile fields marked with *.');
   return;
  }

  let payload:Record<string,unknown>;

  if(activeRole==='freelancer'){
   const linkCheck=normalizeAndValidateLinks(portfolioLinks);
   if(!linkCheck.ok){
    setError(linkCheck.error);
    setStep(1);
    return;
   }
   payload={
    featured_image_id:featuredImage.id,
    title:title.trim(),
    phone:phone.trim(),
    job_title:jobTitle.trim(),
    category,
    location:locationId,
    address:address.trim(),
    min_rate:minRate.trim(),
    max_rate:maxRate.trim(),
    english_level:englishLevel,
    description:description.trim(),
    cv_attachment_ids:cvFiles.map(f=>f.id),
    portfolio_links:linkCheck.items,
   };
  }else{
   if(!tagline.trim()){
    setError('Please enter your company tagline or headline.');
    setStep(2);
    return;
   }
   let cleanWebsite=website.trim();
   if(cleanWebsite){
    if(!/^https?:\/\//i.test(cleanWebsite))cleanWebsite='https://'+cleanWebsite;
    try{
     const parsed=new URL(cleanWebsite);
     if(!['http:','https:'].includes(parsed.protocol)||!parsed.hostname.includes('.')){
      setError('Enter a valid business website or social link (e.g. https://yourcompany.com).');
      return;
     }
    }catch{
     setError('Enter a valid business website or social link.');
     return;
    }
   }
   const existingListings=data?.status?.listings_count||0;
   const hasFirstListing=includeListing&&listingTitle.trim()!==''&&listingDescription.trim()!=='';
   if(!cleanWebsite&&existingListings===0&&!hasFirstListing){
    setError('Provide your business website/social page OR complete your first project or job brief below so talent can verify your company.');
    return;
   }
   if(includeListing&&(listingTitle.trim()!==''||listingDescription.trim()!=='')&&(!listingTitle.trim()||!listingDescription.trim())){
    setError('Please include both a title and brief description for your first project or job.');
    return;
   }
   payload={
    featured_image_id:featuredImage.id,
    title:title.trim(),
    phone:phone.trim(),
    tagline:tagline.trim(),
    category,
    company_size:companySize,
    location:locationId,
    address:address.trim(),
    description:description.trim(),
    website:cleanWebsite,
    ...(hasFirstListing?{
     first_listing:{
      kind:listingKind,
      title:listingTitle.trim(),
      category:listingCategory,
      budget:listingBudget.trim(),
      description:listingDescription.trim(),
     },
    }:{}),
   };
  }

  setBusy(true);
  try{
   await mutate('poblancer/v1/onboarding',session,payload);
   invalidateEditorCache('profile',0,session.user?.id);
   if(data?.profile_id)invalidateEditorCache('profile',data.profile_id,session.user?.id);
   await onCompleted();
  }catch(err){
   setError((err as Error).message||'Could not save your profile right now. Please try again.');
   setBusy(false);
  }
 }

 const listingCategoryOptions=listingKind==='job'
  ?(data?.options.job_categories||[])
  :(data?.options.project_categories||[]);

 return <div className="pob-onboarding-backdrop" role="presentation">
  <section className="pob-onboarding-dialog" role="dialog" aria-modal="true" aria-labelledby="pob-onboarding-title">
   <header className="pob-onboarding-head">
    <div>
     <span className="eyebrow">{justVerified?'Email Verified · Welcome to POBlancer':'Complete Your POBlancer Setup'}</span>
     <h2 id="pob-onboarding-title">{activeRole==='freelancer'?'Set Up Your Freelancer Profile & Portfolio':'Set Up Your Employer Account'}</h2>
     <p>Everything you submit here automatically syncs to your POBlancer dashboard and WordPress account so you never have to enter it twice.</p>
    </div>
    {onLogout&&<button type="button" className="text-button" onClick={onLogout}>Sign out</button>}
   </header>

   <ol className="pob-onboarding-steps" aria-label="Onboarding steps">
    {stepLabels.map((label,idx)=>{
     const num=(idx+1) as 1|2|3;
     return <li key={label} className={step===num?'active':step>num?'done':''}>
      <span>{num}</span>
      <strong>{label}</strong>
     </li>;
    })}
   </ol>

   {loadError&&<div className="pob-onboarding-body">
    <p className="alert" role="alert">{loadError}</p>
    <button type="button" className="button primary" onClick={()=>void load()}>Retry loading setup</button>
   </div>}

   {!data&&!loadError&&<div className="pob-onboarding-body">
    <p role="status">Preparing your profile onboarding…</p>
   </div>}

   {data&&<form className="pob-onboarding-body" onSubmit={handleFinish}>
    {error&&<p className="alert" role="alert">{error}</p>}

    {/* FREELANCER STEP 1: CV & UP TO 3 PORTFOLIO LINKS */}
    {activeRole==='freelancer'&&step===1&&<div className="pob-onboarding-pane">
     <div className="pob-onboarding-callout">
      <strong>Important: Show Your Work &amp; Credentials</strong>
      <p>Your CV and portfolio links are optional to advance, <strong>but strongly important for winning client orders</strong>. Every freelancer on POBlancer — <strong>especially POB Freelancers</strong> — is mandated to showcase their past jobs, live projects, or professional social pages.</p>
      {data.is_pob_freelancer&&<p className="pob-badge-note">POB Freelancer ({data.freelancer_type}): Please attach your CV and share up to 3 links to your past jobs, portfolio, or social pages below.</p>}
     </div>

     <div className="pob-onboarding-section">
      <h3>1. Upload Your CV or Resume <small>(Optional but recommended · PDF, DOC, DOCX, or Image)</small></h3>
      <label className="pob-upload-box">
       <span>{uploadingMedia?'Uploading file…':'Choose CV file(s) to upload'}</span>
       <input type="file" multiple disabled={uploadingMedia||busy} accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/jpeg,image/png,image/webp" onChange={e=>{if(e.target.files)void uploadCvFiles(e.target.files);e.target.value='';}}/>
      </label>
      {cvFiles.length>0&&<ul className="pob-file-list">
       {cvFiles.map(f=><li key={f.id}>
        <a href={f.url} target="_blank" rel="noopener noreferrer">{f.name}</a>
        <button type="button" className="text-button" onClick={()=>setCvFiles(prev=>prev.filter(x=>x.id!==f.id))}>Remove</button>
       </li>)}
      </ul>}
     </div>

     <div className="pob-onboarding-section">
      <h3>2. Past Jobs, Portfolio &amp; Social Links <small>(Up to 3 · Syncs to Dashboard &amp; Public Profile)</small></h3>
      <p className="fine">Add websites, Behance, GitHub, LinkedIn, Instagram, or YouTube links. YouTube &amp; Instagram links also populate your Video Portfolio automatically.</p>
      <div className="pob-links-stack">
       {portfolioLinks.map((item,idx)=><div className="pob-link-pair" key={idx}>
        <label>Link {idx+1} Title / Platform
         <input type="text" maxLength={100} placeholder={idx===0?'e.g. Portfolio Website or Behance':idx===1?'e.g. Instagram Work Page':'e.g. YouTube Demo / GitHub'} value={item.title} onChange={e=>{setNudgeShown(false);setPortfolioLinks(prev=>prev.map((row,i)=>i===idx?{...row,title:e.target.value}:row));}}/>
        </label>
        <label>URL
         <input type="text" maxLength={500} placeholder="https://…" value={item.url} onChange={e=>{setNudgeShown(false);setPortfolioLinks(prev=>prev.map((row,i)=>i===idx?{...row,url:e.target.value}:row));}}/>
        </label>
       </div>)}
      </div>
     </div>

     {nudgeShown&&<div className="pob-onboarding-warning" role="status">
      <strong>Showcase reminder before continuing:</strong> You have not uploaded a CV or added a portfolio/social link yet. Remember that freelancers — <strong>especially POB Freelancers</strong> — are mandated to show their past jobs or social pages. Add one above or click <em>Continue without portfolio</em> to proceed to your profile picture.
     </div>}

     <footer className="pob-onboarding-actions">
      <span className="fine">Step 1 of 3</span>
      <button type="button" className="button primary" disabled={uploadingMedia||busy} onClick={()=>{
       if(nudgeShown){
        const check=normalizeAndValidateLinks(portfolioLinks);
        if(!check.ok){setError(check.error);return;}
        setError('');
        setStep(2);
       }else{
        goStep2();
       }
      }}>
       {uploadingMedia?'Uploading…':nudgeShown?'Continue without portfolio →':'Next: Add Profile Picture →'}
      </button>
     </footer>
    </div>}

    {/* FREELANCER STEP 2 OR EMPLOYER STEP 1: REQUIRED PROFILE PICTURE */}
    {((activeRole==='freelancer'&&step===2)||(activeRole==='employer'&&step===1))&&<div className="pob-onboarding-pane">
     <div className="pob-onboarding-section">
      <h3>{activeRole==='freelancer'?'Upload Your Profile Picture *':'Upload Company Logo or Profile Photo *'}</h3>
      <p>A clear profile photo is <strong>required</strong> before entering the marketplace so clients and collaborators recognize who they are working with.</p>
      <div className="pob-avatar-picker">
       <div className="pob-avatar-preview">
        {featuredImage?.url
         ?<img src={featuredImage.url} alt="Profile preview"/>
         :<span>No image yet</span>}
       </div>
       <div className="pob-avatar-controls">
        <label className="button primary pob-file-trigger">
         <span>{uploadingMedia?'Uploading photo…':featuredImage?'Replace Photo':'Upload Photo (JPG, PNG, WebP)'}</span>
         <input type="file" hidden disabled={uploadingMedia||busy} accept="image/jpeg,image/png,image/gif,image/webp" onChange={e=>{const file=e.target.files?.[0];if(file)void uploadImage(file);e.target.value='';}}/>
        </label>
        <p className="fine">Recommended: Clear square headshot or brand logo, max 8 MB.</p>
       </div>
      </div>
     </div>

     <footer className="pob-onboarding-actions">
      {activeRole==='freelancer'
       ?<button type="button" className="button" disabled={uploadingMedia||busy} onClick={()=>{setError('');setStep(1);}}>← Back</button>
       :<span className="fine">Step 1 of 3</span>}
      <button type="button" className="button primary" disabled={uploadingMedia||busy} onClick={activeRole==='freelancer'?goStep3:goStep2}>
       {uploadingMedia?'Uploading…':activeRole==='freelancer'?'Next: Complete Profile →':'Next: Company Details →'}
      </button>
     </footer>
    </div>}

    {/* EMPLOYER STEP 2: CORE PROFILE */}
    {activeRole==='employer'&&step===2&&<div className="pob-onboarding-pane">
     <div className="pob-onboarding-grid">
      <label>Company / Employer Name *
       <input type="text" required value={title} onChange={e=>setTitle(e.target.value)}/>
      </label>
      <label>Phone / WhatsApp Number *
       <input type="tel" required value={phone} placeholder="+234…" onChange={e=>setPhone(e.target.value)}/>
      </label>
      <label>Company Tagline / Headline *
       <input type="text" required value={tagline} placeholder="e.g. Digital Marketing Agency & Growth Studio" onChange={e=>setTagline(e.target.value)}/>
      </label>
      <label>Industry / Primary Category *
       <select required value={category} onChange={e=>setCategory(e.target.value)}>
        <option value="">Select category…</option>
        {data.options.categories.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}
       </select>
      </label>
      <label>Company Size
       <select value={companySize} onChange={e=>setCompanySize(e.target.value)}>
        <option value="">Select size…</option>
        {['1-10','11-50','51-200','200+'].map(s=><option key={s} value={s}>{s} employees</option>)}
       </select>
      </label>
      <label>Location
       <select value={locationId} onChange={e=>setLocationId(e.target.value)}>
        <option value="">Select location…</option>
        {data.options.locations.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}
       </select>
      </label>
      <label className="pob-full">City / Office Address
       <input type="text" value={address} placeholder="Lagos, Nigeria" onChange={e=>setAddress(e.target.value)}/>
      </label>
      <label className="pob-full">About Your Company *
       <textarea rows={4} required value={description} placeholder="Describe what your business does and the kind of talent you hire." onChange={e=>setDescription(e.target.value)}/>
      </label>
     </div>

     <footer className="pob-onboarding-actions">
      <button type="button" className="button" disabled={busy} onClick={()=>{setError('');setStep(1);}}>← Back</button>
      <button type="button" className="button primary" disabled={busy} onClick={goStep3}>Next: Business Website or First Brief →</button>
     </footer>
    </div>}

    {/* FREELANCER STEP 3: COMPLETE PROFILE */}
    {activeRole==='freelancer'&&step===3&&<div className="pob-onboarding-pane">
     <div className="pob-onboarding-grid">
      <label>Full Name / Display Name *
       <input type="text" required value={title} onChange={e=>setTitle(e.target.value)}/>
      </label>
      <label>Phone / WhatsApp Number *
       <input type="tel" required value={phone} placeholder="+234…" onChange={e=>setPhone(e.target.value)}/>
      </label>
      <label>Professional Title / Headline
       <input type="text" value={jobTitle} placeholder="e.g. SEO Strategist, Brand Designer, Full-Stack Developer" onChange={e=>setJobTitle(e.target.value)}/>
      </label>
      <label>Primary Skill Category *
       <select required value={category} onChange={e=>setCategory(e.target.value)}>
        <option value="">Select category…</option>
        {data.options.categories.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}
       </select>
      </label>
      <label>Location
       <select value={locationId} onChange={e=>setLocationId(e.target.value)}>
        <option value="">Select location…</option>
        {data.options.locations.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}
       </select>
      </label>
      <label>English Proficiency
       <select value={englishLevel} onChange={e=>setEnglishLevel(e.target.value)}>
        <option value="">Select level…</option>
        {(data.options.english_levels||[]).map(l=><option key={l} value={l}>{l}</option>)}
       </select>
      </label>
      <label>Min Hourly Rate (₦)
       <input type="number" min="0" step="100" value={minRate} placeholder="5000" onChange={e=>setMinRate(e.target.value)}/>
      </label>
      <label>Max Hourly Rate (₦)
       <input type="number" min="0" step="100" value={maxRate} placeholder="25000" onChange={e=>setMaxRate(e.target.value)}/>
      </label>
      <label className="pob-full">City / Address
       <input type="text" value={address} placeholder="Lagos, Nigeria" onChange={e=>setAddress(e.target.value)}/>
      </label>
      <label className="pob-full">Bio / About Your Services *
       <textarea rows={4} required value={description} placeholder="Tell clients about your experience, services, and notable outcomes." onChange={e=>setDescription(e.target.value)}/>
      </label>
     </div>

     <footer className="pob-onboarding-actions">
      <button type="button" className="button" disabled={busy} onClick={()=>{setError('');setStep(2);}}>← Back</button>
      <button type="submit" className="button primary" disabled={busy||uploadingMedia}>
       {busy?'Saving Profile & Syncing…':'Complete Profile & Enter Dashboard'}
      </button>
     </footer>
    </div>}

    {/* EMPLOYER STEP 3: BUSINESS WEBSITE OR FIRST JOB/PROJECT */}
    {activeRole==='employer'&&step===3&&<div className="pob-onboarding-pane">
     <div className="pob-onboarding-callout">
      <strong>Verify Business Legitimacy</strong>
      <p>To keep POBlancer safe for freelancers, enter your <strong>company website or social profile</strong> OR submit your <strong>first project/job brief</strong> right below.</p>
     </div>

     <label>Business Website or Official Social Page
      <input type="text" value={website} placeholder="https://yourcompany.com" onChange={e=>setWebsite(e.target.value)}/>
     </label>

     <div className="pob-onboarding-section">
      <label className="check">
       <input type="checkbox" checked={includeListing} onChange={e=>setIncludeListing(e.target.checked)}/>
       <span>Post your first project or job brief now</span>
      </label>

      {includeListing&&<div className="pob-onboarding-grid">
       <label>Brief Type
        <select value={listingKind} onChange={e=>{setListingKind(e.target.value as 'project'|'job');setListingCategory('');}}>
         <option value="project">Freelance Project</option>
         <option value="job">Job Opening</option>
        </select>
       </label>
       <label>Title *
        <input type="text" value={listingTitle} placeholder={listingKind==='job'?'e.g. Digital Marketing Manager':'e.g. Redesign Company Website'} onChange={e=>setListingTitle(e.target.value)}/>
       </label>
       <label>Category
        <select value={listingCategory} onChange={e=>setListingCategory(e.target.value)}>
         <option value="">Select category…</option>
         {listingCategoryOptions.map(o=><option key={o.value} value={o.value}>{o.label}</option>)}
        </select>
       </label>
       <label>{listingKind==='job'?'Monthly Salary (₦)':'Estimated Budget (₦)'}
        <input type="number" min="0" step="500" value={listingBudget} placeholder="100000" onChange={e=>setListingBudget(e.target.value)}/>
       </label>
       <label className="pob-full">Scope / Description *
        <textarea rows={3} value={listingDescription} placeholder="Outline your deliverables, timeline, or requirements." onChange={e=>setListingDescription(e.target.value)}/>
       </label>
      </div>}
     </div>

     <footer className="pob-onboarding-actions">
      <button type="button" className="button" disabled={busy} onClick={()=>{setError('');setStep(2);}}>← Back</button>
      <button type="submit" className="button primary" disabled={busy||uploadingMedia}>
       {busy?'Completing Setup…':'Finish & Open Employer Dashboard'}
      </button>
     </footer>
    </div>}
   </form>}
  </section>
 </div>;
}
