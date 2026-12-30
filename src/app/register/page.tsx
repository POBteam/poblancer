import {headers} from 'next/headers';
import Registration from '@/components/Registration';
import {frontendOrigin, wpOrigin} from '@/lib/server';
import {sessionCookies} from '@/lib/transport.mjs';

export const metadata={title:'Sign Up | POBlancer'};
export const dynamic='force-dynamic';

type RegRole='freelancer'|'employer';
type RegSchema={role:string;home:string;native_url:string;state:'form'|'authenticated'|'closed'|'verification';html?:string;providers_html?:string;provider_handoff?:boolean};

async function fetchInitialRegistration(role:RegRole,clientIp?:string,userAgent?:string,cookieHeader?:string):Promise<RegSchema|null>{
 if(process.env.POB_LOCAL_BUILD_SNAPSHOT==='1')return null;
 const reqHeaders:Record<string,string>={
  Accept:'application/json',
  Origin:frontendOrigin,
  Referer:`${frontendOrigin}/`,
  'X-POB-Frontend':'1',
  'X-Forwarded-Proto':'https',
  'User-Agent':userAgent&&userAgent!=='Mozilla/5.0'?userAgent:'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
 };
 const filteredCookies=sessionCookies(cookieHeader||'');
 if(filteredCookies)reqHeaders.Cookie=filteredCookies;
 if(clientIp){
  reqHeaders['X-Real-IP']=clientIp;
  reqHeaders['X-Forwarded-For']=clientIp;
 }
 try{
  const fb=await fetch(new URL('/?pob_ajax=pob_next_registration',wpOrigin),{
   method:'POST',
   headers:{...reqHeaders,'Content-Type':'application/x-www-form-urlencoded'},
   body:`role=${role}`,
   redirect:'manual',
   cache:'no-store',
   signal:AbortSignal.timeout(10000),
  });
  if(fb.ok){
   const out=await fb.json() as RegSchema;
   if(out&&out.state==='form')return out;
   if(out&&out.state==='authenticated')return out;
  }
  const r=await fetch(new URL('/wp-json/poblancer/v1/registration-schema?role='+role,wpOrigin),{
   headers:reqHeaders,
   redirect:'manual',
   cache:'no-store',
   signal:AbortSignal.timeout(10000),
  });
  if(r.ok){
   const out=await r.json() as RegSchema;
   if(out&&(out.state==='form'||out.state==='authenticated'))return out;
  }
  return null;
 }catch{
  return null;
 }
}

export default async function Page({searchParams}:{searchParams:Promise<{role?:string}>}){
 const query=await searchParams;
 const initialRole:RegRole=query.role==='employer'?'employer':'freelancer';
 const otherRole:RegRole=initialRole==='freelancer'?'employer':'freelancer';
 const h=await headers();
 const clientIp=h.get('cf-connecting-ip')||h.get('x-real-ip')||h.get('x-forwarded-for')?.split(',')[0].trim();
 const userAgent=h.get('user-agent')||undefined;
 const cookieHeader=h.get('cookie')||undefined;
 const primarySchema=await fetchInitialRegistration(initialRole,clientIp,userAgent,cookieHeader);
 return <Registration initialRole={initialRole} initialSchemas={{[initialRole]:primarySchema,[otherRole]:null}}/>;
}
