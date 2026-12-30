'use client';
import Link from 'next/link';
import FreelancerWelcomeVideo from './FreelancerWelcomeVideo';
import NoCaptionYouTubeEmbed from './NoCaptionYouTubeEmbed';
import {publicReactLink} from '../lib/public-routes.mjs';
import {sanitizeCustomerMessage} from '../lib/friendly-messages.mjs';
import {getCachedRegistrationForm, setCachedRegistrationForm, clearRegistrationFormCache, fetchRegistrationForm, prefetchRegistrationForm} from '../lib/registration-cache.mjs';
import {useEffect,useRef,useState} from 'react';
type Registration={role:string;home:string;native_url:string;state:'form'|'authenticated'|'closed'|'verification';html?:string;providers_html?:string;provider_handoff?:boolean};
type InitialSchemas={freelancer?:Registration|null;employer?:Registration|null};
export default function Registration({initialRole,initialSchemas}:{initialRole:'freelancer'|'employer';initialSchemas?:InitialSchemas}){
 const [role,setRole]=useState(initialRole),[schema,setSchema]=useState<Registration|null>(()=>{
  return getCachedRegistrationForm(initialRole)||initialSchemas?.[initialRole]||null;
 }),[error,setError]=useState(''),[busy,setBusy]=useState(false);
 const [inviteToken,setInviteToken]=useState(''),[inviteInfo,setInviteInfo]=useState<any>(null),[inviteErr,setInviteErr]=useState(''),[confirmComm,setConfirmComm]=useState(false),[confirmTraining,setConfirmTraining]=useState(false);
 useEffect(()=>{
  if(typeof window==='undefined')return;
  const tok=new URLSearchParams(location.search).get('invite')||'';
  if(!tok)return;
  setInviteToken(tok);
  fetch('/api/public/community?invite='+encodeURIComponent(tok)).then(async r=>{
   const d=await r.json();
   if(!r.ok)throw new Error(d?.message||'Invalid or expired community invitation.');
   if(d?.invite)setInviteInfo(d.invite);
  }).catch(e=>setInviteErr((e as Error).message));
 },[]);
 useEffect(()=>{
  if(typeof window==='undefined')return;
  if(initialSchemas?.freelancer?.state==='form')setCachedRegistrationForm('freelancer',initialSchemas.freelancer);
  if(initialSchemas?.employer?.state==='form')setCachedRegistrationForm('employer',initialSchemas.employer);
 },[initialSchemas]);
 const host=useRef<HTMLDivElement>(null),result=useRef<HTMLParagraphElement>(null);
 useEffect(()=>{
  let active=true;
  const controller=new AbortController();
  const cached=getCachedRegistrationForm(role)||initialSchemas?.[role]||null;
  if(cached){
   setSchema(cached);
   setError('');
  }else{
   setSchema(null);
   setError('');
  }
  if(result.current)result.current.textContent='';

  if(!cached){
   fetchRegistrationForm(role,{signal:controller.signal})
    .then(out=>{
     if(!active)return;
     setSchema(out);
     const otherRole = role === 'freelancer' ? 'employer' : 'freelancer';
     prefetchRegistrationForm(otherRole);
    })
    .catch(e=>{
     if(active&&e.name!=='AbortError'){
      if(!cached)setError(sanitizeCustomerMessage(e.message,'register'));
     }
    });
  }else{
   const otherRole = role === 'freelancer' ? 'employer' : 'freelancer';
   prefetchRegistrationForm(otherRole);
  }

  return()=>{
   active=false;
   controller.abort();
  };
 },[role]);
 useEffect(()=>{
  const root=host.current;if(!root||schema?.state!=='form')return;
  const form=root.querySelector('form');if(!form)return;
  form.action='/api/register';
  for(const a of form.querySelectorAll<HTMLAnchorElement>('a[href]')){const href=publicReactLink(a.href);if(/^\/(terms|privacy-policy)\//.test(href)){a.href=href;a.target='_blank';a.rel='noopener noreferrer';}}
  if(inviteInfo){
   const emailInput=form.querySelector<HTMLInputElement>('input[type=email],[name*=email]');
   if(emailInput&&!emailInput.value&&inviteInfo.student_email)emailInput.value=inviteInfo.student_email;
   if(inviteInfo.training_confirmed_by_leader){
    const tierSelect=form.querySelector<HTMLSelectElement>('select[name="_freelancer_freelancer_type"]');
    if(tierSelect){
     const trained=[...tierSelect.options].find(o=>o.value.startsWith('POB Internally Trained Freelancer'));
     if(trained)tierSelect.value=trained.value;
    }
   }
  }
  const submit=async(e:Event)=>{
   e.preventDefault();if(!form.reportValidity())return;
   const status=result.current;if(!status)return;
   if(inviteInfo&&!confirmComm){status.textContent='Please accept your community affiliation and marketplace terms before completing registration.';return;}
   if(inviteInfo?.training_confirmed_by_leader&&!confirmTraining){status.textContent='Please confirm your verified training details before completing registration.';return;}
   const password=form.querySelector<HTMLInputElement>('[name$="_password"]'),confirmation=form.querySelector<HTMLInputElement>('[name$="_confirmpassword"]');
   if(password&&confirmation&&password.value!==confirmation.value){status.textContent='The passwords do not match. Please re-enter your password.';confirmation.focus();return;}
   const buttons=[...form.querySelectorAll<HTMLInputElement|HTMLButtonElement>('[type=submit]')];
   if(buttons.some(b=>b.disabled))return;
   buttons.forEach(b=>b.disabled=true);setBusy(true);status.textContent='Submitting your registration…';
   let uncertain=false;
   try{
    const body=new FormData(form);
    if(inviteToken&&inviteInfo&&confirmComm){
     body.set('pob_community_invite',inviteToken);
     body.set('pob_confirm_community_affiliation','1');
     if(inviteInfo.training_confirmed_by_leader&&confirmTraining){
      body.set('pob_confirm_verified_training','1');
     }
    }
    const r=await fetch('/api/register',{method:'POST',credentials:'same-origin',body,cache:'no-store'}),out=await r.json().catch(()=>({}));
    if(r.ok&&out.status){
     status.textContent=sanitizeCustomerMessage(out.msg||out.message,'register')||'Registration complete. Redirecting to your dashboard…';
     form.reset();form.hidden=true;
     if(out.redirect)location.assign('/workspace');
     return;
    }
    if(out&&out.status===false){
     const rawMsg=String(out.msg||out.message||'');
     if(/(?:security check|nonce|expired)/i.test(rawMsg)){
      clearRegistrationFormCache();
      fetchRegistrationForm(role).then(fresh=>{
       if(fresh?.state==='form'&&fresh.html&&host.current){
        const doc=new DOMParser().parseFromString(fresh.html,'text/html');
        const nextNonce=doc.querySelector<HTMLInputElement>('input[name^="nonce_CMB2php_"]');
        const curNonce=form.querySelector<HTMLInputElement>('input[name^="nonce_CMB2php_"]');
        if(nextNonce&&curNonce)curNonce.value=nextNonce.value;
       }else if(fresh?.state==='authenticated'){
        setSchema(fresh);
       }
      }).catch(()=>{});
     }
     const message=sanitizeCustomerMessage(rawMsg,'register');
     status.textContent=message;
     return;
    }
    uncertain=true;
    status.textContent="We couldn't confirm whether your registration completed. Please check your email inbox or try logging in before submitting again. If you need assistance, contact our support team.";
   }catch{
    uncertain=true;
    status.textContent="We couldn't confirm whether your registration completed. Please check your email inbox or try logging in before submitting again. If you need assistance, contact our support team.";
   }finally{
    if(!uncertain){buttons.forEach(b=>b.disabled=false);setBusy(false);}
   }
  };
  form.addEventListener('submit',submit);return()=>form.removeEventListener('submit',submit);
 },[schema,inviteInfo,inviteToken,confirmComm,confirmTraining]);
 function choose(next:'freelancer'|'employer'){if(busy)return;setRole(next);history.replaceState(null,'','/register?role='+next+(inviteToken?'&invite='+encodeURIComponent(inviteToken):''));}
 const defaultHome=process.env.NODE_ENV==='production'?'https://poblancer.pob.com.ng/':'http://poblancer.local/';
 const home=schema?.home||defaultHome;
 return <div className="login-layout registration-layout"><aside className="login-story"><a href="/"><img className="brand-image" src="/brand.png" alt="POBlancer"/></a><div className="registration-story-content">{role==='freelancer'&&<figure className="registration-team"><img src="/images/pob-academy-team-banner.png" width="1536" height="512" alt="POB Academy team, Princesage Online Branding" decoding="async"/></figure>}<div><span className="eyebrow">POB Digital Experts</span><h1>Join POBlancer as a freelancer or employer.</h1><p>We welcome both growing talent and experienced professionals, while POB-branded freelancers are held to verified quality, ethics, and service standards.</p></div>{role==='freelancer'&&<FreelancerWelcomeVideo/>}{role==='employer'&&<div className="employer-signup-video"><NoCaptionYouTubeEmbed videoId="ii3bwrYBsAQ" title="Welcome to POBlancer for employers" loading="lazy"/></div>}</div></aside><main id="main" className="login-main registration"><section><span className="eyebrow">POBlancer</span><h2>Sign Up</h2><nav className="auth-tabs" aria-label="Account type">{(['freelancer','employer'] as const).map(value=><button key={value} className={'button '+(role===value?'primary':'')} aria-pressed={role===value} disabled={busy} onClick={()=>choose(value)}>{value==='freelancer'?'Freelancer':'Employer'}</button>)}</nav>
 {inviteErr&&<p className="alert" role="alert">{inviteErr}</p>}
 {inviteInfo&&role==='freelancer'&&<div className="pob-req-callout" style={{margin:'12px 0'}}>
  <strong>Community Invitation: {inviteInfo.community_name}</strong>
  <p style={{margin:'4px 0 8px'}}>Led by <strong>{inviteInfo.leader_name}</strong>{inviteInfo.training_program?' · Track: '+inviteInfo.training_program:''}. {inviteInfo.training_confirmed_by_leader?'Proposed Category: POB Internally Trained Freelancer (with separate community training origin badge).':'Select your marketplace category below.'} Register with your invited email ({inviteInfo.student_email}).</p>
  <label style={{display:'flex',gap:'8px',alignItems:'flex-start',fontSize:'13.5px',marginBottom:inviteInfo.training_confirmed_by_leader?'8px':'0'}}><input type="checkbox" checked={confirmComm} onChange={e=>setConfirmComm(e.target.checked)}/> <span>I accept my community affiliation with <strong>{inviteInfo.community_name}</strong>{inviteInfo.training_confirmed_by_leader?' and proposed POB Internally Trained Freelancer category':''}, and agree to POBlancer marketplace terms.</span></label>
  {inviteInfo.training_confirmed_by_leader&&<label style={{display:'flex',gap:'8px',alignItems:'flex-start',fontSize:'13.5px'}}><input type="checkbox" checked={confirmTraining} onChange={e=>setConfirmTraining(e.target.checked)}/> <span>I confirm that my training under <strong>{inviteInfo.leader_name}</strong> ({inviteInfo.training_program||inviteInfo.community_name}) is verified and accurate.</span></label>}
 </div>}
 {error&&<p className="alert" role="alert">{error}</p>}
 {!schema&&!error&&<p role="status">Loading registration…</p>}
 {schema?.state==='authenticated'&&<><p>You are already signed in.</p><Link className="button primary" href="/workspace" prefetch={false}>Open dashboard</Link></>}
 {schema?.state==='closed'&&<p>Registration is currently closed.</p>}
 {schema?.state==='verification'&&<p>Security verification is required to complete registration. Please refresh the page or contact our support team.</p>}
 {schema?.state==='form'&&<><div ref={host} dangerouslySetInnerHTML={{__html:schema.html||''}}/>{schema.providers_html&&!schema.provider_handoff&&<div dangerouslySetInnerHTML={{__html:schema.providers_html}}/>}</>}
 <p ref={result} className="register-result" role="status" aria-live="polite"/><p>Already have an account? <Link href="/login" prefetch={false}>Log In</Link></p></section></main></div>;
}
