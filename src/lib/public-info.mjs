import {parsePublicHtml,all,byClass,byTag,text,firstText,publicLink} from './public-home.mjs';
import {safeDetailNode} from './public-detail.mjs';
export const infoTitles={'become-seller':'Become Seller',contact:'Contact us',terms:'Terms and Conditions for POBlancer','privacy-policy':'Privacy Policy','refund_returns-2':'Return Policy',faq:'Frequently Asked Questions'};
export function extractInfoPage(html,slug,origin){
 if(!Object.hasOwn(infoTitles,slug))throw new Error('Unknown page.');
 const office='No. 40 Olarenwaju Street, Akoka, Lagos, Nigeria';
 if(slug==='terms')html=html.replaceAll('No. 4 Majaro Street, Onike, Sabo, Lagos, Nigeria',office)
  .replaceAll('freelancer@pob.com.ng','freelancer@pob.ng');
 if(slug==='contact')html=html.replaceAll('No. 4 Majaro Street, Onike, Sabo, Yaba','Princesage Online Branding (POB)<br>'+office)
  .replaceAll('freelance@pob.com.ng | info@pob.com.ng','freelancer@pob.ng');
 const root=parsePublicHtml(html),widget=id=>all(root,n=>n.attrs['data-id']===id)[0],safe=n=>safeDetailNode(n,origin),image=id=>publicLink(byTag(widget(id),'img')[0]?.attrs.src,origin);
 const faq=id=>byClass(widget(id),'elementor-accordion-item').map(n=>({question:firstText(n,'elementor-accordion-title'),answer:safe(byClass(n,'elementor-tab-content')[0])}));
 const feature=id=>({title:firstText(widget(id),'title'),description:firstText(widget(id),'description'),icon:(byTag(widget(id),'i')[0]?.attrs.class||'').split(' ').find(x=>x.startsWith('flaticon-'))||'flaticon-security'});
 const common={slug,title:infoTitles[slug]};
 if(slug==='become-seller')return {...common,kind:/** @type {'seller'} */('seller'),hero:{title:text(widget('52a95f6')),description:text(widget('71d8e88')),button:text(widget('b6d85af'))},tabs:byClass(widget('1fe806a'),'elementor-tab-content').map((n,i)=>({label:i?'For Hiring':'For Freelancing',body:safe(n)})),intro:{title:text(widget('b09c16d')),description:text(widget('80bfba1')),features:['1a188d9','51c69b4','2922d5a','3f3d378'].map(feature)},groups:{title:text(widget('0f56362')),intro:text(widget('23595ce')),features:['46a3ed6','a7a2c50','27f0f8e','ec3017c'].map(feature),image:image('fb16054')},counters:all(root,n=>n.attrs['data-widget_type']==='counter.default').map(n=>({label:firstText(n,'elementor-counter-title'),value:Number(byClass(n,'elementor-counter-number')[0]?.attrs['data-to-value'])||0,suffix:firstText(n,'elementor-counter-number-suffix')})),team:{hidden:all(root,n=>(n.attrs.class||'').includes('elementor-hidden-desktop')&&(n.attrs.class||'').includes('elementor-hidden-mobile')&&all(n,x=>x.attrs['data-id']==='bd05f72').length>0).length>0,title:text(widget('bd05f72')),description:text(widget('50ad6c7')),members:['0a08a12','366de29','0e0d82c','1d2088e','d129fe2'].map(id=>({body:safe(widget(id)),image:image(id)}))},trust:{title:text(widget('2ae6a882')),body:safe(widget('3781cc2b')),button:text(widget('7cf267a1'))},banner:image('adcb7dd'),faqTitle:text(widget('037d129')),faqIntro:text(widget('f1c4873')),faq:faq('a4bf8cc')};
 if(slug==='contact'){
  const form=byTag(widget('4f6042b'),'form')[0];if(!form)throw new Error('Contact form unavailable.');
  return {...common,kind:/** @type {'contact'} */('contact'),hero:{title:text(widget('f432e18')),description:text(widget('da762c0'))},introTitle:text(widget('7a2d73f')),intro:text(widget('cd88752')),address:safe(widget('11a54e9')),formTitle:text(widget('41523ac')),formIntro:text(widget('7cf39ea')),map:'https://maps.google.com/maps?q='+encodeURIComponent(office)+'&output=embed',form:{id:byTag(form,'input').find(n=>n.attrs.name==='_wpcf7')?.attrs.value||'',fields:all(form,n=>['input','textarea'].includes(n.tag)&&n.attrs.type!=='hidden'&&['form-control','your-email','your-message'].includes(n.attrs.name)).map(n=>({name:n.attrs.name,type:n.tag==='textarea'?'textarea':n.attrs.type,placeholder:n.attrs.placeholder||'',maxLength:Number(n.attrs.maxlength)||400,required:n.attrs['aria-required']==='true'}))},faqTitle:text(widget('32488bb')),faqIntro:text(widget('4b5c62f')),faq:faq('a031b30')};
 }
 if(slug==='faq')return {...common,kind:/** @type {'faq'} */('faq'),faqTitle:text(widget('13cc8a0')),faqIntro:text(widget('ecac57b')),faq:faq('ed4c143')};
 const body=slug==='terms'?widget('aaa8b21'):all(root,n=>n.attrs.id==='main')[0];
 if(!body||text(body).length<200)throw new Error('Page content unavailable.');
 return {...common,kind:/** @type {'legal'} */('legal'),subtitle:slug==='terms'?text(widget('bbad914')):'',body:safe(body)};
}
