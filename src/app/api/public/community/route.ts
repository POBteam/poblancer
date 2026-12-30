import {resolveWordPressOrigin,wpPublicHeaders,wpClientIpHeaders} from '../../../../lib/public-routes.mjs';

export async function GET(request:Request){
 const params=new URL(request.url).searchParams;
 const slug=params.get('slug');
 const invite=params.get('invite');
 const page=params.get('page');
 const perPage=params.get('per_page');
 try{
  const origin=resolveWordPressOrigin();
  const endpoint=new URL('/wp-json/poblancer/v1/community/public',origin);
  if(slug)endpoint.searchParams.set('slug',slug);
  if(invite)endpoint.searchParams.set('invite',invite);
  if(page)endpoint.searchParams.set('page',page);
  if(perPage)endpoint.searchParams.set('per_page',perPage);
  const res=await fetch(endpoint,{
   headers:wpPublicHeaders('application/json',origin,wpClientIpHeaders(request)),
   cache:invite?'no-store':undefined,
   next:invite?undefined:{revalidate:60,tags:['public-communities']},
   signal:AbortSignal.timeout(10000),
  });
  const ct=res.headers.get('content-type')||'';
  if(!ct.includes('application/json')){
   return Response.json(invite?{message:'Could not validate invitation.'}:{communities:[]},{status:502,headers:{'Cache-Control':'no-store'}});
  }
  const data=await res.json().catch(()=>({communities:[]}));
  return Response.json(data,{status:res.ok?200:res.status,headers:{'Cache-Control':(!res.ok||invite)?'no-store':'public, max-age=60','X-Content-Type-Options':'nosniff'}});
 }catch{
  return Response.json(invite?{message:'Could not validate invitation.'}:{communities:[]},{status:invite?502:200,headers:{'Cache-Control':'no-store'}});
 }
}
