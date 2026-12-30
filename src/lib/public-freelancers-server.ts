import 'server-only';
import snapshot from '../data/freelancers-source.json';
import profiles from '../data/freelancer-profiles.json';
import {extractFreelancers,extractFreelancerProfile,freelancerQuery} from './public-freelancers.mjs';
import {resolveWordPressOrigin,wpPublicHeaders} from './public-routes.mjs';
import {fetchWpArchiveHtml} from './wp-public-fetch';
const origin=resolveWordPressOrigin();
export function initialFreelancers(){return extractFreelancers(snapshot.html,origin);}
export async function readFreelancers(input:URLSearchParams,extraHeaders:Record<string,string>={}){
  const query=freelancerQuery(input),page=query.get('paged')||'1';query.delete('paged');
  const html=await fetchWpArchiveHtml({origin,basePath:'/freelancers/',query,page,extraHeaders,fetchInit:{next:{revalidate:300,tags:['public-freelancers']}},errorMessage:'Unable to load freelancers at this time.'});
  return extractFreelancers(html,origin);
}
export async function readFreelancerProfile(slug:string){if(!/^[a-z0-9][a-z0-9-]{0,240}$/.test(slug))return null;const path=`/freelancer/${slug}/`,snapshot=(profiles as Record<string,string>)[path];try{const response=await fetch(new URL(path,origin),{next:{revalidate:300,tags:['public-freelancer-profiles']},headers:wpPublicHeaders('text/html',origin),signal:AbortSignal.timeout(15000)});if(response.status===404)return null;if(!response.ok||Number(response.headers.get('content-length'))>2000000)throw new Error('Unavailable');return extractFreelancerProfile(await response.text(),origin,path);}catch{if(snapshot)return extractFreelancerProfile(snapshot,origin,path);throw new Error('Could not load this freelancer. Please try again.');}}
