import {resolveWordPressOrigin,wpPublicHeaders,wpClientIpHeaders} from '../../../../../lib/public-routes.mjs';

export async function GET(request:Request){
 const params=new URL(request.url).searchParams;
 const serviceId=Number(params.get('service_id')||0);
 const freelancerId=Number(params.get('freelancer_id')||0);
 if((!Number.isInteger(serviceId)||serviceId<=0)&&(!Number.isInteger(freelancerId)||freelancerId<=0)){
  return Response.json({message:'Select a valid service or freelancer.'},{status:400,headers:{'Cache-Control':'no-store'}});
 }
 try{
  const origin=resolveWordPressOrigin();
  const endpoint=new URL('/wp-json/poblancer/v1/consultancy/slots',origin);
  if(serviceId>0)endpoint.searchParams.set('service_id',String(serviceId));
  if(freelancerId>0)endpoint.searchParams.set('freelancer_id',String(freelancerId));
  const tz=params.get('timezone');
  if(tz)endpoint.searchParams.set('timezone',tz);
  const days=params.get('days');
  if(days)endpoint.searchParams.set('days',days);
  const res=await fetch(endpoint,{
   headers:wpPublicHeaders('application/json',origin,wpClientIpHeaders(request)),
   cache:'no-store',
   signal:AbortSignal.timeout(12000),
  });
  const data=await res.json().catch(()=>({days:[]}));
  return Response.json(data,{status:res.ok?200:res.status,headers:{'Cache-Control':'no-store','X-Content-Type-Options':'nosniff'}});
 }catch{
  return Response.json({message:'Could not load available appointment slots right now. Please try again.'},{status:502,headers:{'Cache-Control':'no-store'}});
 }
}
