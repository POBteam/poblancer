import {resolveWordPressOrigin} from '../../lib/public-routes.mjs';

const origin=resolveWordPressOrigin();

type PortfolioLink={title:string;url:string};

function displayHost(url:string){
 try{return new URL(url).hostname.replace(/^www\./i,'');}catch{return url;}
}

export default async function PublicPortfolioLinks({id}:{id:number}){
 if(!id||process.env.POB_LOCAL_BUILD_SNAPSHOT==='1')return null;
 try{
  const r=await fetch(new URL('/wp-json/poblancer/v1/portfolio-links?id='+id,origin),{
   next:{revalidate:60,tags:['public-portfolio-links-'+id]},
   signal:AbortSignal.timeout(8000),
  });
  if(!r.ok)return null;
  const data=await r.json();
  const items:PortfolioLink[]=Array.isArray(data.items)?data.items.filter((i:any)=>i&&typeof i.url==='string'&&i.url.trim()!==''):[];
  if(!items.length)return null;
  return <section className="portfolio-links-showcase" aria-labelledby="portfolio-links-heading">
   <h2 id="portfolio-links-heading">Portfolio &amp; Work Showcase</h2>
   <ul className="portfolio-links-grid">
    {items.map((item,idx)=><li key={item.url+idx}>
     <a className="portfolio-link-card" href={item.url} target="_blank" rel="noopener noreferrer">
      <strong>{item.title||displayHost(item.url)}</strong>
      <span>{displayHost(item.url)} ↗</span>
     </a>
    </li>)}
   </ul>
  </section>;
 }catch{
  return null;
 }
}
