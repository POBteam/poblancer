import 'server-only';
import {extractServices,serviceQuery,privateServiceQuery} from './public-services.mjs';
import assetMap from '../data/service-assets.json';
import snapshot from '../data/services-source.json';
import {resolveWordPressOrigin,wpPublicHeaders} from './public-routes.mjs';
import {fetchWpArchiveHtml} from './wp-public-fetch';
const origin=resolveWordPressOrigin();
export function serviceAssets(data:ReturnType<typeof extractServices>){return {...data,cards:data.cards.map(c=>({...c,image:asset(c.image),avatar:asset(c.avatar)}))};}
function asset(url:string){try{return (assetMap as Record<string,string>)[new URL(url,origin).pathname]||url;}catch{return url;}}
export function initialServices(){return serviceAssets(extractServices(snapshot.html,origin));}
export async function readServices(params:URLSearchParams,extraHeaders:Record<string,string>={}){
 const query=serviceQuery(params),page=query.get('paged')||'1';query.delete('paged');
 const fetchInit=privateServiceQuery(query)?{cache:'no-store' as const}:{next:{revalidate:300,tags:['public-services']}};
 if (!query.size) {
  const endpoint = new URL('/wp-json/wp/v2/pages?slug=services&_fields=content.rendered', origin);
  try {
   const response = await fetch(endpoint, {...fetchInit, headers: wpPublicHeaders('application/json', origin, extraHeaders), signal: AbortSignal.timeout(15000)});
   if (response.ok) {
    const records = await response.json();
    const fragment = records[0]?.content?.rendered;
    if (typeof fragment === 'string') {
     const listing = extractServices(fragment,origin,true);
     const total = Number(listing.count.match(/Showing all ([0-9]+) results/i)?.[1]);
     if (listing.pages === 1 && total > 0 && total === listing.cards.length) {
      const perPage = 6;
      const pages = Math.ceil(total / perPage);
      const current = Math.min(Number(page), pages);
      const offset = (current - 1) * perPage;
      const layout = initialServices();
      return serviceAssets({...listing, hero: layout.hero, groups: layout.groups, page: current, pages,
       cards: listing.cards.slice(offset, offset + perPage),
       count: `Showing ${offset + 1} - ${Math.min(offset + perPage,total)} of ${total} results`});
     }
    }
   } else {
    console.error('[readServices] wp/v2/pages non-ok', { status: response.status });
   }
  } catch (err) {
   console.error('[readServices] wp/v2/pages error', { error: err instanceof Error ? err.message : String(err) });
  }
 }
 const html=await fetchWpArchiveHtml({
  origin,
  basePath:'/services/',
  compactServiceArchive:true,
  query,
  page,
  extraHeaders,
  fetchInit,
  errorMessage:'Unable to load service results at this time.',
  sizeErrorMessage:'Unable to display service results. Please refine your search.',
 });
 const results = extractServices(html,origin);
 if (results.page !== Number(page)) throw new Error('WordPress returned a different service results page.');
 return serviceAssets(results);
}
