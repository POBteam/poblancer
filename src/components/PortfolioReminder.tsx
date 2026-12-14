'use client';
import {useEffect,useState} from 'react';
import {createPortal} from 'react-dom';
import './portfolio-reminder.css';

export default function PortfolioReminder({submitted}:{submitted:boolean}){
 const [visible,setVisible]=useState(false);
 const [closed,setClosed]=useState(false);
 useEffect(()=>{
  const section=document.getElementById('portfolio-links');
  if(!section||closed)return;
  const observer=new IntersectionObserver(([entry])=>setVisible(!entry.isIntersecting));
  observer.observe(section);
  return ()=>observer.disconnect();
 },[closed]);
 function jump(){
  const section=document.getElementById('portfolio-links');
  if(!section)return;
  section.focus({preventScroll:true});
  section.scrollIntoView({block:'start',behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
 }
 if(!visible||closed)return null;
 return createPortal(<aside className="qa-float" aria-label="Portfolio reminder">
  <button type="button" className="qa-jump" aria-controls="portfolio-links" onClick={jump}>
   <span aria-hidden="true" className="qa-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect x="4" y="5" width="16" height="16" rx="2"/><rect x="9" y="3" width="6" height="4" rx="1" fill="#ffdc54"/><path d="m8 14 3 3 5-6"/></svg></span>
   <span><strong>Portfolio for QA review</strong><small>{submitted?'View your submission':'Add your work samples'} <span aria-hidden="true">→</span></small></span>
  </button>
  <button type="button" className="qa-dismiss" aria-label="Dismiss portfolio reminder" onClick={()=>setClosed(true)}>×</button>
 </aside>,document.body);
}
