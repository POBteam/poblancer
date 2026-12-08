'use client';
import {useEffect,useRef,useState} from 'react';
import Link from 'next/link';
import {useSearchParams} from 'next/navigation';
import {sanitizeCustomerMessage} from '@/lib/friendly-messages.mjs';

type VerifyState='loading'|'verified'|'already'|'error';

export default function VerifyEmail(){
 const searchParams=useSearchParams();
 const userId=searchParams.get('user_id')||'';
 const approveKey=searchParams.get('approve-key')||searchParams.get('approve_key')||'';
 const started=useRef(false);

 const [state,setState]=useState<VerifyState>('loading');
 const [message,setMessage]=useState('Verifying your email address and preparing your POBlancer account…');
 const [redirectTo,setRedirectTo]=useState('/workspace?verified=1');
 const [resendInput,setResendInput]=useState('');
 const [resendBusy,setResendBusy]=useState(false);
 const [resendStatus,setResendStatus]=useState('');
 const [resendError,setResendError]=useState('');

 useEffect(()=>{
  if(started.current)return;
  started.current=true;
  if(!userId||!approveKey){
   setState('error');
   setMessage('This verification link is incomplete or missing confirmation details. Request a new verification email below.');
   return;
  }
  let cancelled=false;
  (async()=>{
   try{
    const r=await fetch('/api/verify-email',{
     method:'POST',
     credentials:'same-origin',
     headers:{'Content-Type':'application/json'},
     body:JSON.stringify({user_id:Number(userId),approve_key:approveKey}),
    });
    const out=await r.json().catch(()=>({}));
    if(cancelled)return;
    if(r.ok&&out.authenticated){
     const target=typeof out.redirect==='string'&&out.redirect.startsWith('/')?out.redirect:'/workspace';
     const nextUrl=target==='/workspace'?'/workspace?verified=1':target;
     setRedirectTo(nextUrl);
     setState('verified');
     setMessage(typeof out.message==='string'&&out.message.trim()?out.message:'Your email is verified! Signing you into your POBlancer dashboard now…');
     setTimeout(()=>{location.assign(nextUrl);},900);
     return;
    }
    if(r.ok&&out.already_verified){
     setState('already');
     setMessage(typeof out.message==='string'&&out.message.trim()?out.message:'Your email address is already verified. Sign in to access your POBlancer account.');
     return;
    }
    setState('error');
    const errText=typeof out.message==='string'&&out.message.trim()?out.message:sanitizeCustomerMessage(out.message||'','login');
    setMessage(errText||'This verification link is invalid or has expired. You can request a fresh verification email below.');
   }catch{
    if(cancelled)return;
    setState('error');
    setMessage('We could not complete email verification right now. Please try again or request a new verification link below.');
   }
  })();
  return()=>{cancelled=true;};
 },[userId,approveKey]);

 async function handleResend(e:React.FormEvent<HTMLFormElement>){
  e.preventDefault();
  const log=resendInput.trim();
  if(!log){setResendError('Enter the email address or username you registered with.');return;}
  setResendBusy(true);setResendError('');setResendStatus('');
  try{
   const r=await fetch('/api/resend-verification',{
    method:'POST',
    credentials:'same-origin',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify({log}),
   });
   const out=await r.json().catch(()=>({}));
   if(!r.ok||out.sent===false){
    throw new Error(typeof out.message==='string'&&out.message.trim()?out.message:'Could not resend verification email. Please check your email address and try again.');
   }
   setResendStatus(typeof out.message==='string'&&out.message.trim()?out.message:'If an unverified account matches that email or username, a new verification link has been sent to your inbox.');
  }catch(err){
   setResendError((err as Error).message);
  }finally{
   setResendBusy(false);
  }
 }

 return <div className="login-layout verify-email-layout">
  <aside className="login-story">
   <a href="/"><img className="brand-image" src="/brand.png" alt="POBlancer"/></a>
   <div className="registration-story-content">
    <figure className="registration-team"><img src="/images/pob-academy-team-banner.png" width="1536" height="512" alt="POB Academy team, Princesage Online Branding" decoding="async"/></figure>
    <div>
     <span className="eyebrow">POB Digital Experts</span>
     <h1>Confirm your email address and step straight into your POBlancer workspace.</h1>
    </div>
   </div>
  </aside>
  <main id="main" className="login-main">
   <a className="back-link" href="/">← Back to website</a>
   <section className="verify-email-card">
    <span className="eyebrow">Account Verification</span>
    <h2>{state==='loading'?'Verifying Your Email':state==='verified'?'Email Verified':state==='already'?'Already Verified':'Verification Needed'}</h2>
    <p className={state==='error'?'alert':'notice'} role={state==='error'?'alert':'status'}>{message}</p>

    {state==='loading'&&<p className="verify-email-hint">Please wait while we confirm your link and sign you in automatically…</p>}

    {state==='verified'&&<div className="verify-email-actions">
     <a className="button primary" href={redirectTo}>Continue to Dashboard</a>
    </div>}

    {state==='already'&&<div className="verify-email-actions">
     <Link className="button primary" href="/login" prefetch={false}>Sign In to Your Account</Link>
     <Link className="button secondary" href="/" prefetch={false}>Browse Marketplace</Link>
    </div>}

    {state==='error'&&<div className="verify-resend-box">
     <h3>Need a new verification link?</h3>
     <p>Enter your registered email address or username and we will send a fresh link to <strong>pob.com.ng</strong>.</p>
     {resendStatus&&<p className="notice" role="status">{resendStatus}</p>}
     {resendError&&<p className="alert" role="alert">{resendError}</p>}
     <form onSubmit={handleResend}>
      <label>Email or username
       <input type="text" value={resendInput} onChange={e=>setResendInput(e.target.value)} placeholder="you@example.com" autoComplete="username" required/>
      </label>
      <button type="submit" className="primary" disabled={resendBusy}>{resendBusy?'Sending link…':'Resend Verification Email'}</button>
     </form>
     <p className="verify-email-links"><Link href="/login" prefetch={false}>Back to Sign In</Link> · <Link href="/register" prefetch={false}>Create Account</Link></p>
    </div>}
   </section>
  </main>
 </div>;
}
