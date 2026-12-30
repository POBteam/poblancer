import 'server-only';
import snapshot from '../data/jobs-source.json';
import assets from '../data/job-assets.json';
import {extractJobs,jobQuery} from './public-jobs.mjs';
import {resolveWordPressOrigin} from './public-routes.mjs';
import {fetchWpArchiveHtml} from './wp-public-fetch';
const origin=resolveWordPressOrigin();
function mapped(data:ReturnType<typeof extractJobs>){return {...data,cards:data.cards.map(card=>({...card,image:(assets as Record<string,string>)[new URL(card.image,origin).pathname]||card.image}))};}
export function initialJobs(){return mapped(extractJobs(snapshot.html,origin));}
export async function readJobs(input:URLSearchParams,extraHeaders:Record<string,string>={}){
  const query=jobQuery(input),page=query.get('paged')||'1';query.delete('paged');
  const html=await fetchWpArchiveHtml({origin,basePath:'/jobs/',query,page,extraHeaders,fetchInit:{next:{revalidate:300,tags:['public-jobs']}},errorMessage:'Unable to load jobs at this time.'});
  return mapped(extractJobs(html,origin));
}
