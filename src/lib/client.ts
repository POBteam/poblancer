import {createSessionReader} from './session-read.mjs';
export type Session={authenticated:boolean;nonce?:string;login_nonce?:string;home:string;original_login:string;register:string;logout?:string;captcha?:boolean;user?:{name:string;id:number};workspace?:any};
const sessionReader=createSessionReader({refreshSession:()=>getSession(),fetchRead:async(path:string,nonce:string,signal?:AbortSignal)=>{
 const r=await fetch('/api/wp/poblancer/v1/'+path,{credentials:'same-origin',cache:'no-store',headers:{'X-WP-Nonce':nonce},signal});
 return {status:r.status,body:await r.json()};
}});
export async function getSession(options?:{workspace?:boolean;view?:string}):Promise<Session> {
 const params=new URLSearchParams();
 if(options?.workspace)params.set('workspace','1');
 if(options?.view)params.set('view',options.view);
 const query=params.toString()?('?'+params.toString()):'';
 const r=await fetch('/api/session'+query,{method:'POST',credentials:'same-origin',cache:'no-store'});
 const data=await r.json();if(!r.ok)throw new Error(data.message||'Unable to connect to POBlancer. Please try again.');sessionReader.remember(data);return data;
}
export async function api(path:string,nonce:string,signal?:AbortSignal) {
 const {status,body:data}=await sessionReader.read(path,nonce,signal);
 if(status<200||status>=300)throw new Error(data.message||'Unable to load your account.');return data;
}
export function sessionNonce(session:Session):string{return sessionReader.credential(session)||'';}
export async function upload(file:File,nonceOrSession:string|Session){
 const nonce=typeof nonceOrSession==='string'?nonceOrSession:sessionNonce(nonceOrSession);
 const body=new FormData();
 body.append('file',file,file.name);
 const r=await fetch('/api/wp/wp/v2/media',{method:'POST',credentials:'same-origin',headers:{'X-WP-Nonce':nonce},body});
 const out=await r.json();
 if(!r.ok||!out?.id)throw new Error(out?.message||'Unable to upload file.');
 return out;
}
export function configuration(session:Session):Record<string,string> {
 const base=location.origin+'/api/wp/poblancer/v1/';
 return {nonce:session.nonce||'',home:session.home,login:'/login',register:'/register',assetBase:'/legacy/',mediaApi:location.origin+'/api/wp/wp/v2/media',...Object.fromEntries(Object.entries({api:'workspace',supportApi:'support',listingsApi:'listings',viewsApi:'page-views',addonsApi:'addons',editorApi:'service-editor',termsApi:'editor-terms',messagesApi:'messages',profileApi:'profile',toolsApi:'account-tool',collectionApi:'collection',employerEditorApi:'employer-editor',managementApi:'management',contractApi:'contract'}).map(([k,v])=>[k,base+v]))};
}
