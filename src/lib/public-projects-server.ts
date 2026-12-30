import 'server-only';
import {extractProjects,projectQuery} from './public-projects.mjs';
import snapshot from '../data/projects-source.json';
import assets from '../data/project-assets.json';
import {resolveWordPressOrigin} from './public-routes.mjs';
import {fetchWpArchiveHtml} from './wp-public-fetch';
const origin=resolveWordPressOrigin();
function mapped(data:ReturnType<typeof extractProjects>){return {...data,rows:data.rows.map(row=>({...row,logo:(assets as Record<string,string>)[new URL(row.logo,origin).pathname]||row.logo}))};}
export function initialProjects(){return mapped(extractProjects(snapshot.html,origin));}
export async function readProjects(input:URLSearchParams,extraHeaders:Record<string,string>={}){
  const query=projectQuery(input),page=query.get('paged')||'1';query.delete('paged');
  const html=await fetchWpArchiveHtml({origin,basePath:'/projects/',query,page,extraHeaders,fetchInit:{next:{revalidate:300,tags:['public-projects']}},errorMessage:'Unable to load projects at this time.'});
  return mapped(extractProjects(html,origin));
}
