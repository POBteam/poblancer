import {resolveWordPressOrigin,wpPublicHeaders,wpClientIpHeaders} from '../../../../../lib/public-routes.mjs';

export async function GET(request:Request){
 const params=new URL(request.url).searchParams;
 const id=params.get('id');
 const ids=params.get('ids');
 if(!id&&!ids){
  return Response.json({badges:[],exclusive:false},{headers:{'Cache-Control':'no-store'}});
 }
 try{
  const origin=resolveWordPressOrigin();
  const endpoint=new URL('/wp-json/poblancer/v1/community/badges',origin);
  if(id)endpoint.searchParams.set('id',id);
  if(ids)endpoint.searchParams.set('ids',ids);
  const res=await fetch(endpoint,{
   headers:wpPublicHeaders('application/json',origin,wpClientIpHeaders(request)),
   next:{revalidate:60,tags:['public-communities']},
   signal:AbortSignal.timeout(10000),
  });
  if(!res.ok)throw new Error('Upstream unavailable');
  const data=await res.json();
  return Response.json(data,{headers:{'Cache-Control':'public, max-age=60','X-Content-Type-Options':'nosniff'}});
 }catch{
  return Response.json(ids?{items:{}}:{badges:[],exclusive:false},{headers:{'Cache-Control':'no-store'}});
 }
}
