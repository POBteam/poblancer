'use client';
import {useEffect,useState} from 'react';

export type PublicBadge={
 id:number;
 community_id:number;
 community_slug:string;
 community_name:string;
 label:string;
 logo_url?:string;
 leader_name?:string;
 description?:string;
 verified:boolean;
 verification_status:'verified'|'member';
 awarded_at?:string|null;
};

export type PublicBadgeInfo={
 user_id:number;
 post_id:number;
 tier:string;
 exclusive:boolean;
 badges:PublicBadge[];
};

export function BadgeStrip({info,compact=false}:{info:PublicBadgeInfo|null;compact?:boolean}){
 if(!info||(!info.exclusive&&!info.badges?.length))return null;
 return <div className={'pob-badge-strip'+(compact?' pob-badge-compact':'')} aria-label="Exclusive and community affiliations">
  {info.exclusive&&<span className="pob-exclusive-pill" title="Administrator-verified POB Exclusive Freelancer">★ POB Exclusive</span>}
  {(info.badges||[]).map(b=><a key={b.id} className={'pob-comm-pill '+(b.verified?'pob-comm-verified':'pob-comm-member')} href={'/communities/'+encodeURIComponent(b.community_slug)} title={b.verified?'Confirmed by '+b.leader_name:'Community member - '+b.community_name}>
   {b.logo_url&&<img src={b.logo_url} alt="" width="16" height="16"/>}
   <span>{b.label}</span>
  </a>)}
 </div>;
}

export default function CommunityBadges({targetId,compact=false,preloaded}:{targetId:number;compact?:boolean;preloaded?:PublicBadgeInfo|null}){
 const [info,setInfo]=useState<PublicBadgeInfo|null>(preloaded||null);
 useEffect(()=>{
  if(preloaded!==undefined){setInfo(preloaded);return;}
  let active=true;
  if(!targetId)return;
  fetch('/api/public/community/badges?id='+targetId).then(r=>r.json()).then(d=>{
   if(active&&d&&(d.exclusive||Array.isArray(d.badges)))setInfo(d);
  }).catch(()=>{});
  return()=>{active=false;};
 },[targetId,preloaded]);
 return <BadgeStrip info={info} compact={compact}/>;
}
