import 'server-only';
import {extractDetail} from './public-detail.mjs';
import sources from '../data/detail-sources.json';
import {resolveWordPressOrigin,wpPublicHeaders} from './public-routes.mjs';
const origin=resolveWordPressOrigin();
export async function readDetail(kind:string,slug:string){if(!['job','service','project'].includes(kind)||!(/^[a-z0-9][a-z0-9-]{0,240}$/).test(slug))return null;const path=`/${kind}/${slug}/`,snapshot=(sources as Record<string,string>)[path];try{const response=await fetch(new URL(path,origin),{next:{revalidate:300,tags:['public-details']},headers:wpPublicHeaders('text/html',origin),signal:AbortSignal.timeout(15000)});if(response.status===404)return null;if(!response.ok||Number(response.headers.get('content-length'))>2000000)throw new Error('Unavailable');return extractDetail(await response.text(),kind,origin,path);}catch{if(snapshot)return extractDetail(snapshot,kind,origin,path);throw new Error('Unable to load this listing. Please try again.');}}
