import {notFound} from 'next/navigation';
import {PublicHeader,PublicFooter} from '../../../components/public/PublicChrome';
import HomeMenuBehavior from '../../../components/public/HomeMenuBehavior';
import {resolveWordPressOrigin,wpPublicHeaders} from '../../../lib/public-routes.mjs';
import '../../home.css';
import '../../home-fidelity.css';
import '../../about-v2/about.css';
import '../../services/services.css';
import '../../freelancers/freelancers.css';

export const revalidate=120;

async function loadCommunity(slug:string,page:number){
 try{
  const origin=resolveWordPressOrigin();
  const u=new URL('/wp-json/poblancer/v1/community/public',origin);
  u.searchParams.set('slug',slug);
  u.searchParams.set('page',String(page));
  u.searchParams.set('per_page','24');
  const res=await fetch(u,{
   headers:wpPublicHeaders('application/json',origin),
   next:{revalidate:120,tags:['public-communities']},
   signal:AbortSignal.timeout(10000),
  });
  if(res.status===404)return null;
  if(!res.ok)return null;
  return await res.json();
 }catch{return null;}
}

export default async function CommunityDetailPage({params,searchParams}:{params:Promise<{slug:string}>;searchParams?:Promise<{page?:string}>}){
 const {slug}=await params;
 const sp=searchParams?await searchParams:{};
 const requestedPage=Math.max(1,Number.parseInt(String(sp?.page||'1'),10)||1);
 const data=await loadCommunity(slug,requestedPage);
 if(!data?.community)notFound();
 const comm=data.community;
 const members=Array.isArray(data.members)?data.members:[];
 const services=Array.isArray(data.services)?data.services:[];
 const pg=data.pagination||{page:1,per_page:24,total:members.length,total_pages:1};
 const curPage=Number(pg.page)||1;
 const totalPages=Math.max(1,Number(pg.total_pages)||1);
 const totalMembers=Number(pg.total)??members.length;
 const baseHref='/communities/'+encodeURIComponent(slug);
 const pageHref=(p:number)=>p<=1?baseHref:baseHref+'?page='+p;
 const startPage=Math.max(1,curPage-2);
 const endPage=Math.min(totalPages,startPage+4);
 const pageNums=Array.from({length:endPage-startPage+1},(_,i)=>startPage+i);

 return <div className="public-home public-about public-services public-freelancers public-communities">
  <HomeMenuBehavior/>
  <PublicHeader categories={[]} active="freelancers"/>
  <main id="main">
   <nav className="services-breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a> / <a href="/communities">Communities</a><span>/ {comm.name}</span></nav>
   <section className="services-hero">
    <div style={{display:'flex',gap:'20px',alignItems:'center',flexWrap:'wrap'}}>
     {comm.logo_url&&<img src={comm.logo_url} width="88" height="88" alt={comm.name} style={{borderRadius:'12px',background:'#fff',padding:'6px',objectFit:'contain'}}/>}
     <div>
      <span className="pob-exclusive-pill">Approved POB Community</span>
      <h1 style={{marginTop:'8px'}}>{comm.name}</h1>
      <p>Led by <strong>{comm.leader_name}</strong> · Specialization: {comm.specialization}</p>
     </div>
    </div>
   </section>

   <section className="services-results">
    {comm.description&&<div className="panel" style={{padding:'20px',marginBottom:'24px'}}><div dangerouslySetInnerHTML={{__html:comm.description}}/></div>}

    {comm.achievements?.length>0&&<div className="panel" style={{padding:'20px',marginBottom:'24px'}}>
     <h2>Verified Community Highlights</h2>
     <ul>{comm.achievements.map((a:string,i:number)=><li key={i}>{a}</li>)}</ul>
    </div>}

    <h2>Approved Community Members ({totalMembers})</h2>
    {!members.length?<p>Members will appear here once approved and confirmed.</p>
    :<>
     <div className="freelancers-grid">
      {members.map((m:any)=><article className="freelancer-card" key={m.user_id}>
       {m.exclusive&&<span className="freelancer-featured">Exclusive</span>}
       {m.avatar&&<img className="freelancer-avatar" src={m.avatar} width="90" height="90" alt="" loading="lazy"/>}
       <h3><a href={'/freelancer/'+encodeURIComponent(m.slug)}>{m.name}</a></h3>
       <p className="freelancer-job">{m.job_title||m.tier}</p>
       <div className="pob-badge-strip pob-badge-compact" style={{justifyContent:'center',marginBottom:'10px'}}>
        <span className={'pob-comm-pill '+(m.verified?'pob-comm-verified':'pob-comm-member')}>{m.badge}</span>
       </div>
       <div className="freelancer-card-meta"><span>{m.tier}</span></div>
       <a className="freelancer-profile-link" href={'/freelancer/'+encodeURIComponent(m.slug)}>View Profile ↗</a>
      </article>)}
     </div>
     {totalPages>1&&<nav className="services-pagination" aria-label="Community member pages">
      {curPage>1&&<a href={pageHref(curPage-1)} aria-label="Previous member page">‹</a>}
      {pageNums.map(p=><a key={p} href={pageHref(p)} aria-current={p===curPage?'page':undefined}>{p}</a>)}
      {curPage<totalPages&&<a href={pageHref(curPage+1)} aria-label="Next member page">›</a>}
     </nav>}
    </>}

    {services.length>0&&<div style={{marginTop:'36px'}}>
     <h2>Available Member Services</h2>
     <div className="services-grid">
      {services.map((s:any)=><article className="home-service" key={s.id}>
       <div className="home-service-media"><a href={'/service/'+encodeURIComponent(s.slug)}>{s.image&&<img src={s.image} width="495" height="370" loading="lazy" alt=""/>}</a></div>
       <div className="home-service-body"><h3><a href={'/service/'+encodeURIComponent(s.slug)}>{s.title}</a></h3><p>{s.author}</p></div>
      </article>)}
     </div>
    </div>}
   </section>
  </main>
  <PublicFooter/>
 </div>;
}
