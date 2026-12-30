import 'server-only';
import snapshot from '../data/employers-source.json';
import profiles from '../data/employer-profiles.json';
import {extractEmployers,extractEmployerProfile,employerQuery} from './public-employers.mjs';
import {resolveWordPressOrigin,wpPublicHeaders} from './public-routes.mjs';
import {fetchWpArchiveHtml} from './wp-public-fetch';
const origin=resolveWordPressOrigin();
export function initialEmployers(){return extractEmployers(snapshot.html,origin);}
export async function readEmployers(input:URLSearchParams,extraHeaders:Record<string,string>={}){
  const query=employerQuery(input),page=query.get('paged')||'1';query.delete('paged');
  const html=await fetchWpArchiveHtml({origin,basePath:'/employers/',query,page,extraHeaders,fetchInit:{next:{revalidate:300,tags:['public-employers']}},errorMessage:'Unable to load employers at this time.'});
  const data=extractEmployers(html,origin),parent=query.getAll('filter-location[]')[0];
  if(parent){
    const config=JSON.parse(html.match(/var wp_freeio_opts\s*=\s*({.*?});/s)?.[1]||'{}');
    if(typeof config.ajax_nonce!=='string')throw new Error('Location source unavailable.');
    const regions=await fetch(new URL('/wp-admin/admin-ajax.php',origin),{method:'POST',headers:wpPublicHeaders('application/json',origin,{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest',Origin:origin,...extraHeaders}),body:new URLSearchParams({action:'wpjb_process_change_location',parent,taxonomy:'location',security:config.ajax_nonce}),next:{revalidate:300,tags:['public-employer-regions']},signal:AbortSignal.timeout(15000)});
    if(!regions.ok)throw new Error('Locations unavailable.');
    const options=await regions.json();
    if(!Array.isArray(options)||options.length>500)throw new Error('Invalid locations.');
    const state=data.groups.find(g=>g.label==='Location')?.fields[1];
    if(state)state.options=[{value:'',label:'Filter by State',selected:false},...options.filter(o=>/^\d+$/.test(String(o.id))&&typeof o.name==='string').map(o=>({value:String(o.id),label:o.name.slice(0,160),selected:false}))];
  }
  return data;
}
export async function readEmployerProfile(slug:string){if(!/^[a-z0-9][a-z0-9-]{0,240}$/.test(slug))return null;const path=`/employer/${slug}/`,snapshot=(profiles as Record<string,string>)[path];try{const response=await fetch(new URL(path,origin),{next:{revalidate:300,tags:['public-employer-profiles']},headers:wpPublicHeaders('text/html',origin),signal:AbortSignal.timeout(15000)});if(response.status===404)return null;if(!response.ok||Number(response.headers.get('content-length'))>2000000)throw new Error('Unavailable');return extractEmployerProfile(await response.text(),origin,path);}catch{if(snapshot)return extractEmployerProfile(snapshot,origin,path);throw new Error('Unable to load this employer profile. Please try again.');}}
