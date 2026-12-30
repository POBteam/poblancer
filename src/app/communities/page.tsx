import {PublicHeader,PublicFooter} from '../../components/public/PublicChrome';
import HomeMenuBehavior from '../../components/public/HomeMenuBehavior';
import {resolveWordPressOrigin,wpPublicHeaders} from '../../lib/public-routes.mjs';
import '../home.css';
import '../home-fidelity.css';
import '../about-v2/about.css';
import '../services/services.css';
import '../freelancers/freelancers.css';

export const revalidate=120;
export const metadata={title:'Communities | POBlancer - POB Digital Experts'};

async function loadCommunities(page:number){
 try{
  const origin=resolveWordPressOrigin();
  const u=new URL('/wp-json/poblancer/v1/community/public',origin);
  u.searchParams.set('page',String(page));
  u.searchParams.set('per_page','24');
  const res=await fetch(u,{
   headers:wpPublicHeaders('application/json',origin),
   next:{revalidate:120,tags:['public-communities']},
   signal:AbortSignal.timeout(10000),
  });
  if(!res.ok)return {communities:[],pagination:{page:1,per_page:24,total:0,total_pages:1}};
  const data=await res.json();
  return {
   communities:Array.isArray(data?.communities)?data.communities:[],
   pagination:data?.pagination||{page:1,per_page:24,total:0,total_pages:1},
  };
 }catch{return {communities:[],pagination:{page:1,per_page:24,total:0,total_pages:1}};}
}

export default async function CommunitiesPage({searchParams}:{searchParams?:Promise<{page?:string}>}){
 const sp=searchParams?await searchParams:{};
 const requestedPage=Math.max(1,Number.parseInt(String(sp?.page||'1'),10)||1);
 const {communities:list,pagination:pg}=await loadCommunities(requestedPage);
 const curPage=Number(pg.page)||1;
 const totalPages=Math.max(1,Number(pg.total_pages)||1);
 return <div className="public-home public-about public-services public-freelancers public-communities">
  <HomeMenuBehavior/>
  <PublicHeader categories={[]} active="freelancers"/>
  <main id="main">
   <nav className="services-breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a><span>/ Communities</span></nav>
   <section className="services-hero">
    <div>
     <h1>POBlancer Approved Communities</h1>
     <p>Discover vetted professional talent communities led by POB Exclusive Freelancers across creative, marketing, engineering, and business tracks.</p>
    </div>
   </section>
   <section className="services-results" aria-label="Approved communities directory">
    {!list.length?<div className="panel" style={{padding:'28px'}}><p>Approved talent communities will appear here as community leaders launch cohorts on POBlancer.</p><a className="button primary" href="/freelancers">Browse All Freelancers</a></div>
    :<><div className="freelancers-grid">
     {list.map((c:any)=><article className="freelancer-card" key={c.id}>
      {c.logo_url&&<img className="freelancer-avatar" src={c.logo_url} width="90" height="90" alt={c.name+' logo'} loading="lazy"/>}
      <h2><a href={'/communities/'+encodeURIComponent(c.slug)}>{c.name}</a></h2>
      <p className="freelancer-job">{c.specialization||'Verified POB Partner Community'}</p>
      <div className="freelancer-card-meta"><span>Leader: {c.leader_name||'POB Exclusive Leader'}</span><span>{c.member_count||0} members</span></div>
      <a className="freelancer-profile-link" href={'/communities/'+encodeURIComponent(c.slug)}>Explore Community ↗</a>
     </article>)}
    </div>
    {totalPages>1&&<nav className="services-pagination" aria-label="Communities directory pages">
     {curPage>1&&<a href={curPage-1<=1?'/communities':'/communities?page='+(curPage-1)} aria-label="Previous page">‹</a>}
     {Array.from({length:totalPages},(_,i)=>i+1).map(p=><a key={p} href={p<=1?'/communities':'/communities?page='+p} aria-current={p===curPage?'page':undefined}>{p}</a>)}
     {curPage<totalPages&&<a href={'/communities?page='+(curPage+1)} aria-label="Next page">›</a>}
    </nav>}</>}
   </section>
  </main>
  <PublicFooter/>
 </div>;
}
