'use client';
import {useEffect,useRef,useState} from 'react';
import {getSession,api,type Session} from '../../lib/client';
import {mutate,plain} from '../../components/ScreenTools';

export default function Checkout(){
 const [session,setSession]=useState<Session|null>(null),[data,setData]=useState<any>(null),[error,setError]=useState(''),[busy,setBusy]=useState(false),[reviewed,setReviewed]=useState(false),[selectedGw,setSelectedGw]=useState('');
 const pending=useRef(false);

 useEffect(()=>{
  let active=true;
  getSession().then(async s=>{
   if(!s.authenticated){location.assign('/login');return;}
   setSession(s);
   const q=new URLSearchParams(location.search);
   const order=q.get('order');
   if(order&&q.get('verify')==='1'&&s.nonce){
    try{await mutate('poblancer/v1/agreements/pay',s,{action:'verify_order',order_id:Number(order)});}catch{}
   }
   const out=await api('commerce'+(order?'?order='+encodeURIComponent(order):''),s.nonce!);
   if(active){
    setData(out);
    if(out?.gateways?.length===1)setSelectedGw(out.gateways[0].id);
   }
  }).catch(e=>{if(active)setError(e.message);});
  return()=>{active=false;};
 },[]);

 return <main id="main" className="react-checkout">
  <a href="/">← Back to POBlancer</a>
  <h1>{data?.order?'Order received':'Checkout'}</h1>
  {!data&&!error&&<p role="status">Loading your order…</p>}
  {data?.order?<>
   <h2>Order #{data.order}</h2>
   <p>Status: <strong>{data.status}</strong></p>
   <p>Total: {plain(data.total)}</p>
   {data.status==='pending'&&<p role="status">Payment is awaiting confirmation from your payment provider.</p>}
   <div dangerouslySetInnerHTML={{__html:data.instructions}}/>
   <div style={{display:'flex',gap:'12px',flexWrap:'wrap',marginTop:'12px'}}>
    <a className="button primary" href="/workspace#consultations">Calls &amp; Consultations</a>
    <a className="button" href="/workspace#agreements">View Project Agreements</a>
    <a className="button" href="/workspace#bought-services">Open Bought Services</a>
   </div>
  </>:data&&<form onChange={()=>setReviewed(false)} onSubmit={async e=>{
   e.preventDefault();
   if(pending.current||!session)return;
   pending.current=true;setBusy(true);setError('');
   const values=Object.fromEntries(new FormData(e.currentTarget));
   try{
    if(!reviewed){
     const review=await mutate('poblancer/v1/commerce',session,{...values,action:'review'});
     if(review.result==='failure')throw new Error(plain(review.messages||'Check your billing details.'));
     setData(await api('commerce',session.nonce!));
     setReviewed(true);
     return;
    }
    const out=await mutate('poblancer/v1/commerce',session,{...values,action:'checkout',checkout_nonce:data.nonce});
    if(out.result!=='success')throw new Error(plain(out.messages||out.msg||'Checkout was not confirmed.'));
    const redirectStr=String(out.redirect||'');
    const url=new URL(redirectStr,session.home);
    const id=url.pathname.match(/\/order-received\/(\d+)/)?.[1];
    if(url.origin===new URL(session.home).origin&&id){
     location.assign('/checkout?order='+id);
     return;
    }
    if(url.protocol==='https:'||url.origin===new URL(session.home).origin){
     location.assign(url.href);
     return;
    }
    throw new Error('Unable to redirect safely to the payment gateway. Please check your dashboard orders.');
   }catch(err){setError((err as Error).message);}
   finally{pending.current=false;setBusy(false);}
  }}>
   <fieldset disabled={busy}>
    <h2>Your order</h2>
    {data.items.map((item:any,i:number)=><p key={i}>{item.title} × {item.quantity}: {plain(item.total)}</p>)}
    <strong>Total: {plain(data.total)}</strong>
    <h2>Billing details</h2>
    {data.fields.map((f:any)=><label key={f.name}>{f.label}{f.required?' *':''}{Object.keys(f.options).length?<select name={f.name} onChange={async e=>{if(f.name==='billing_country'&&session){try{const updated=await api('commerce?country='+encodeURIComponent(e.target.value),session.nonce!);setData((old:any)=>({...old,fields:updated.fields}));}catch(err){setError((err as Error).message);}}}} required={f.required} defaultValue={f.value||''}><option value="">Choose an option</option>{Object.entries(f.options).map(([value,label])=><option key={value} value={value}>{String(label)}</option>)}</select>:<input name={f.name} type={['email','tel','number'].includes(f.type)?f.type:'text'} required={f.required} defaultValue={f.value||''}/>}</label>)}
    <label>Order notes<textarea name="order_comments" maxLength={2000}/></label>
    <h2>Payment method</h2>
    {data.gateways.length?data.gateways.map((g:any)=><label key={g.id}><input type="radio" name="payment_method" value={g.id} required checked={selectedGw===g.id||(data.gateways.length===1)} onChange={()=>setSelectedGw(g.id)}/> <strong>{g.title}</strong> {g.mode==='test'&&<span className="badge" style={{marginLeft:'6px'}}>Sandbox / Test Mode</span>}<p>{g.description}</p></label>):<p role="alert">No payment method is available in this checkout yet. Please contact support.</p>}
    {data.terms&&<label><input type="checkbox" name="terms" value="1" required/> I agree to the <a href="/terms" target="_blank" rel="noopener noreferrer">terms and conditions</a>.</label>}
    <button className="button primary" disabled={busy||!data.gateways.length}>{busy?'Processing…':reviewed?'Proceed to Payment':'Review Order'}</button>
   </fieldset>
  </form>}
  {error&&<p role="alert">{error}</p>}
 </main>;
}
