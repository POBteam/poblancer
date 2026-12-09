import {headers} from 'next/headers';
import Registration from '@/components/Registration';
import {frontendOrigin, wpOrigin} from '@/lib/server';

export const metadata={title:'Sign Up | POBlancer'};
export const dynamic='force-dynamic';

type RegRole='freelancer'|'employer';
type RegSchema={role:string;home:string;native_url:string;state:'form'|'authenticated'|'closed'|'verification';html?:string;providers_html?:string;provider_handoff?:boolean};
type CachedEntry={value:RegSchema;expires:number};

const SCHEMA_TTL_MS=300_000;
const schemaCache=new Map<RegRole,CachedEntry>();

async function fetchInitialRegistration(role:RegRole,clientIp?:string,userAgent?:string):Promise<RegSchema|null>{
 if(process.env.POB_LOCAL_BUILD_SNAPSHOT==='1')return null;
 const now=Date.now();
 const cached=schemaCache.get(role);
 if(cached&&cached.expires>now)return cached.value;
 const reqHeaders:Record<string,string>={
  Accept:'application/json',
  Origin:frontendOrigin,
  Referer:`${frontendOrigin}/`,
  'X-POB-Frontend':'1',
  'X-Forwarded-Proto':'https',
  'User-Agent':userAgent&&userAgent!=='Mozilla/5.0'?userAgent:'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
 };
 if(clientIp){
  reqHeaders['X-Real-IP']=clientIp;
  reqHeaders['X-Forwarded-For']=clientIp;
 }
 try{
  const r=await fetch(new URL('/wp-json/poblancer/v1/registration-schema?role='+role,wpOrigin),{
   headers:reqHeaders,
   redirect:'manual',
   cache:'no-store',
   signal:AbortSignal.timeout(10000),
  });
  if(r.ok){
   const out=await r.json() as RegSchema;
   if(out&&out.state==='form'){
    schemaCache.set(role,{value:out,expires:now+SCHEMA_TTL_MS});
    return out;
   }
  }
  const fb=await fetch(new URL('/?pob_ajax=pob_next_registration',wpOrigin),{
   method:'POST',
   headers:{...reqHeaders,'Content-Type':'application/x-www-form-urlencoded'},
   body:`role=${role}`,
   redirect:'manual',
   cache:'no-store',
   signal:AbortSignal.timeout(10000),
  });
  if(!fb.ok)return cached?.value??null;
  const out=await fb.json() as RegSchema;
  if(out&&out.state==='form'){
   schemaCache.set(role,{value:out,expires:now+SCHEMA_TTL_MS});
   return out;
  }
  return cached?.value??null;
 }catch{
  return cached?.value??null;
 }
}

export default async function Page({searchParams}:{searchParams:Promise<{role?:string}>}){
 const query=await searchParams;
 const initialRole:RegRole=query.role==='employer'?'employer':'freelancer';
 const otherRole:RegRole=initialRole==='freelancer'?'employer':'freelancer';
 const h=await headers();
 const clientIp=h.get('cf-connecting-ip')||h.get('x-real-ip')||h.get('x-forwarded-for')?.split(',')[0].trim();
 const userAgent=h.get('user-agent')||undefined;
 const primarySchema=await fetchInitialRegistration(initialRole,clientIp,userAgent);
 const cachedOther=schemaCache.get(otherRole);
 const secondarySchema=cachedOther&&cachedOther.expires>Date.now()?cachedOther.value:null;
 return <Registration initialRole={initialRole} initialSchemas={{[initialRole]:primarySchema,[otherRole]:secondarySchema}}/>;
}
