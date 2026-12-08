import Registration from '@/components/Registration';
import {resolveWordPressOrigin} from '@/lib/public-routes.mjs';

export const metadata={title:'Sign Up | POBlancer'};
export const revalidate=300;

async function fetchInitialRegistration(role:'freelancer'|'employer'){
 if(process.env.POB_LOCAL_BUILD_SNAPSHOT==='1')return null;
 try{
  const origin=resolveWordPressOrigin();
  const r=await fetch(new URL('/?pob_ajax=pob_next_registration&role='+role,origin),{
   next:{revalidate:300,tags:['public-registration-form']},
   signal:AbortSignal.timeout(4000),
  });
  if(!r.ok)return null;
  const out=await r.json();
  return out&&out.state==='form'?out:null;
 }catch{
  return null;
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
