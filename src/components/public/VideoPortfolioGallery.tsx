'use client';
import NoCaptionYouTubeEmbed from '../NoCaptionYouTubeEmbed';
import './portfolio-player.css';
import {useRef,useState} from 'react';
export type PortfolioVideo={provider:'youtube'|'vimeo'|'instagram'|'facebook'|'upload';video_id:string;title:string;aspect:'16:9'|'9:16';attachment_id?:number;url?:string};
function facebookEmbedSrc(videoId:string,rawUrl?:string){
 if(rawUrl&&/^https:\/\/(www\.|m\.|web\.)?facebook\.com\//i.test(rawUrl)){
  return 'https://www.facebook.com/plugins/video.php?href='+encodeURIComponent(rawUrl)+'&show_text=false&autoplay=1';
 }
 if(videoId.startsWith('reel_')){
  return 'https://www.facebook.com/plugins/video.php?href='+encodeURIComponent('https://www.facebook.com/reel/'+videoId.slice(5)+'/')+'&show_text=false&autoplay=1';
 }
 if(videoId.startsWith('watch_')){
  return 'https://www.facebook.com/plugins/video.php?href='+encodeURIComponent('https://www.facebook.com/watch/?v='+videoId.slice(6))+'&show_text=false&autoplay=1';
 }
 return '';
}
export default function VideoPortfolioGallery({items}:{items:PortfolioVideo[]}){
 const modal=useRef<HTMLDialogElement>(null),rail=useRef<HTMLDivElement>(null),[selected,setSelected]=useState<number|null>(null);
 const video=selected===null?null:items[selected];
 function open(index:number){setSelected(index);modal.current?.showModal();}
 return items.length?<section className="video-portfolio"><div className="portfolio-heading"><h2>Video portfolio</h2>{items.length>1&&<div><button type="button" aria-label="Previous portfolio videos" onClick={()=>rail.current?.scrollBy({left:-300,behavior:'smooth'})}>‹</button><button type="button" aria-label="Next portfolio videos" onClick={()=>rail.current?.scrollBy({left:300,behavior:'smooth'})}>›</button></div>}</div><div ref={rail} className="portfolio-rail">{items.map((item,i)=><button type="button" className="portfolio-tile" key={item.provider+item.video_id} onClick={()=>open(i)}><span className={'portfolio-poster '+(item.aspect==='9:16'?'portrait':'')}>{item.provider==='youtube'&&<img src={'https://i.ytimg.com/vi/'+item.video_id+'/hqdefault.jpg'} alt="" loading="lazy" style={{width:'100%',height:'100%',objectFit:'cover'}}/>}<span aria-hidden="true">▶</span></span><strong>{item.title}</strong><small>{item.aspect==='9:16'?'Portrait':'Landscape'} video</small></button>)}</div>
 <dialog ref={modal} className={'portfolio-dialog '+(video?.aspect==='9:16'?'portrait':'')} onClose={()=>setSelected(null)}><button type="button" className="portfolio-close" aria-label="Close portfolio video" onClick={()=>modal.current?.close()}>×</button>{video&&<><div className="portfolio-player" key={video.provider+video.video_id}>{video.provider==='upload'&&video.url?<video src={video.url} controls autoPlay playsInline preload="metadata" controlsList="nodownload"/>:video.provider==='youtube'?<NoCaptionYouTubeEmbed videoId={video.video_id} title={video.title} autoplay loading="eager"/>:video.provider==='vimeo'?<iframe title={video.title} src={'https://player.vimeo.com/video/'+video.video_id+'?autoplay=1&title=0&byline=0&portrait=0&dnt=1'} sandbox="allow-scripts allow-same-origin allow-presentation" allow="autoplay; encrypted-media; picture-in-picture"/>:video.provider==='facebook'?<iframe title={video.title} src={facebookEmbedSrc(video.video_id,video.url)} sandbox="allow-scripts allow-same-origin allow-presentation" allow="autoplay; encrypted-media; picture-in-picture" referrerPolicy="strict-origin-when-cross-origin"/>:<iframe title={video.title} src={'https://www.instagram.com/p/'+video.video_id+'/embed/'} sandbox="allow-scripts allow-same-origin allow-presentation" allow="autoplay; encrypted-media; picture-in-picture" referrerPolicy="strict-origin-when-cross-origin"/>}{video.provider!=='upload'&&video.provider!=='youtube'&&<div className="portfolio-embed-header-guard" aria-hidden="true"/>}{video.provider==='instagram'&&<div className="portfolio-embed-footer-guard" aria-hidden="true"/>}</div><div className="portfolio-caption"><span>{video.title}</span>{items.length>1&&<div><button type="button" aria-label="Previous video" onClick={()=>setSelected((selected!+items.length-1)%items.length)}>‹</button><span>{selected!+1} / {items.length}</span><button type="button" aria-label="Next video" onClick={()=>setSelected((selected!+1)%items.length)}>›</button></div>}</div></>}</dialog></section>:null;
}
