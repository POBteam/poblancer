import 'server-only';
import {extractServices,serviceQuery,privateServiceQuery} from './public-services.mjs';
import assetMap from '../data/service-assets.json';
import snapshot from '../data/services-source.json';
import {resolveWordPressOrigin} from './public-routes.mjs';
import {fetchWpArchiveHtml} from './wp-public-fetch';
const origin=resolveWordPressOrigin();
export function serviceAssets(data:ReturnType<typeof extractServices>){return {...data,cards:data.cards.map(c=>({...c,image:asset(c.image),avatar:asset(c.avatar)}))};}
function asset(url:string){try{return (assetMap as Record<string,string>)[new URL(url,origin).pathname]||url;}catch{return url;}}
export function initialServices(){return serviceAssets(extractServices(snapshot.html,origin));}
export async function readServices(params:URLSearchParams){
 const query=serviceQuery(params),page=query.get('paged')||'1';query.delete('paged');
 const fetchInit=privateServiceQuery(query)?{cache:'no-store' as const}:{next:{revalidate:300,tags:['public-services']}};
 const html=await fetchWpArchiveHtml({
  origin,
  basePath:'/services/',
  compactServiceArchive:true,
  query,
  page,
  fetchInit,
  errorMessage:'Unable to load service results at this time.',
  sizeErrorMessage:'Unable to display service results. Please refine your search.',
 });
 const results = extractServices(html,origin);
 if (results.page !== Number(page)) throw new Error('WordPress returned a different service results page.');
 return serviceAssets(results);
}
