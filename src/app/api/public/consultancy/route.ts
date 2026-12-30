import {resolveWordPressOrigin,wpPublicHeaders,wpClientIpHeaders} from '../../../../lib/public-routes.mjs';

export async function GET(request:Request){
 const id=Number(new URL(request.url).searchParams.get('id')||0);
 if(!Number.isInteger(id)||id<=0){
  return Response.json({message:'Check the listing reference.'},{status:400,headers:{'Cache-Control':'no-store'}});
 }
 try{
  const origin=resolveWordPressOrigin();
  const endpoint=new URL('/wp-json/poblancer/v1/consultancy/public-config',origin);
  endpoint.searchParams.set('id',String(id));
  const res=await fetch(endpoint,{
   headers:wpPublicHeaders('application/json',origin,wpClientIpHeaders(request)),
   next:{revalidate:60,tags:['public-consultancy','public-consultancy-'+id]},
   signal:AbortSignal.timeout(10000),
  });
  if(res.status===404)return Response.json({id,calls_enabled:false,booking:null},{headers:{'Cache-Control':'public, max-age=60'}});
  if(!res.ok)throw new Error('Upstream unavailable');
  const data=await res.json();
  return Response.json(data,{headers:{'Cache-Control':'public, max-age=60','X-Content-Type-Options':'nosniff'}});
 }catch{
  return Response.json({id,calls_enabled:false,booking:null},{headers:{'Cache-Control':'no-store'}});
 }
}
