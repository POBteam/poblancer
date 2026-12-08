import Registration from '@/components/Registration';
import {frontendOrigin, wpOrigin} from '@/lib/server';

export const metadata={title:'Sign Up | POBlancer'};
export const revalidate=300;

type RegRole='freelancer'|'employer';
type RegSchema={role:string;home:string;native_url:string;state:'form'|'authenticated'|'closed'|'verification';html?:string;providers_html?:string;provider_handoff?:boolean};
type CachedEntry={value:RegSchema;expires:number};

const SCHEMA_TTL_MS=300_000;
const schemaCache=new Map<RegRole,CachedEntry>();

async function fetchInitialRegistration(role:RegRole):Promise<RegSchema|null>{
 if(process.env.POB_LOCAL_BUILD_SNAPSHOT==='1')return null;
 const now=Date.now();
 const cached=schemaCache.get(role);
 if(cached&&cached.expires>now)return cached.value;
 try{
  const r=await fetch(new URL('/?pob_ajax=pob_next_registration',wpOrigin),{
   method:'POST',
   headers:{
    Accept:'application/json',
    Origin:frontendOrigin,
    Referer:`${frontendOrigin}/`,
    'X-POB-Frontend':'1',
    'Content-Type':'application/x-www-form-urlencoded',
    'User-Agent':'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36',
   },
   body:`role=${role}`,
   cache:'no-store',
   signal:AbortSignal.timeout(5000),
  });
  if(!r.ok)return cached?.value??null;
  const out=await r.json() as RegSchema;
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
 const initialRole=query.role==='employer'?'employer':'freelancer';
 const [freelancerSchema,employerSchema]=await Promise.all([
  fetchInitialRegistration('freelancer'),
  fetchInitialRegistration('employer'),
 ]);
 return <Registration initialRole={initialRole} initialSchemas={{freelancer:freelancerSchema,employer:employerSchema}}/>;
}
