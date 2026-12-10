import {PublicHeader,PublicFooter} from '../../components/public/PublicChrome';
import HomeMenuBehavior from '../../components/public/HomeMenuBehavior';
import HomeMotion from '../../components/public/HomeMotion';
import '../home.css';
import '../home-fidelity.css';
import '../about-v2/about.css';
import '../[info]/info.css';

export const metadata={
 title:'POB Work Ethics & Onboarding Rules | POBlancer - POB Digital Experts',
 robots:{index:false,follow:false}
};

export default function WorkEthicsPage(){
 return <div className="public-home public-about public-info info-page-terms">
  <HomeMenuBehavior/><HomeMotion/>
  <PublicHeader categories={[]} active="info"/>
  <main id="main">
   <article className="info-wrap legal-content">
    <h1>POB Freelancer Work Ethics Rules &amp; Onboarding Guide</h1>
    <p className="legal-subtitle">Princesage Online Branding (POB) Standards for POB Internally Trained &amp; POB Experienced Freelancers</p>

    <h2>Section 1: Core Community Rules and Ethics</h2>
    <h3>Communication and Respect</h3>
    <ul>
     <li><strong>Zero Tolerance for Toxicity:</strong> Treat every freelancer in this community with respect. Healthy criticism on project outputs is welcome; personal insults are not.</li>
     <li><strong>Professional Boundaries:</strong> Keep all client details strictly confidential. Never reach out to our marketplace clients directly outside of our approved channels. Doing so results in an immediate ban from the platform.</li>
     <li><strong>No WhatsApp Operations:</strong> All project-related communication happens inside ClickUp and Slack (or POBlancer workspace). Do not create private WhatsApp groups with other team members to discuss client tasks.</li>
    </ul>

    <h3>Job Ethics and Ownership</h3>
    <ul>
     <li><strong>No Ghosting:</strong> If a personal emergency happens, tell management immediately. Silence is the ultimate contract killer.</li>
     <li><strong>Smart Tool Execution:</strong> We strongly encourage you to leverage AI tools to make your workflow faster and more efficient. However, you must ensure the output feels humanly executed. No AI glitches, robotic text, or unedited delivery will be accepted by management.</li>
     <li><strong>File Cleanliness:</strong> Deliver organized project files such as layered design files, clean code comments, or labeled video timelines. Someone else should be able to open your file and understand it instantly.</li>
    </ul>

    <h2>Section 2: The 70/30 Deadline and Safety Net Rule</h2>
    <ul>
     <li><strong>The 70 Percent Progress Milestone:</strong> You must have 70 percent of the project completed 3 days before the final client deadline.</li>
     <li><strong>The 3 Day Support Window:</strong> At the 3 day mark (70 percent checkpoint), management reviews your progress. If you are stuck, facing technical issues, or falling behind, we trigger our safety net.</li>
     <li><strong>The Reassignment Protocol:</strong> If you cannot meet the deadline expectations at the 70 percent mark, the task can be shared or reassigned to another qualified POB freelancer to complete the remaining 30 percent, with fair proportional payout splitting agreed in advance.</li>
    </ul>

    <h2>Section 3: Portfolio Promotion and Visibility</h2>
    <ul>
     <li><strong>Rights and Ownership:</strong> You retain rights to your creative works and may post them on your personal social media pages.</li>
     <li><strong>Platform Promotion:</strong> When POBlancer promotes work on corporate pages or advertisements, private contact numbers or emails are never displayed; leads are routed straight back to your POBlancer profile on <code>pob.com.ng</code>.</li>
    </ul>

    <h2>Section 4: Digital Tools, Invoicing and Payouts</h2>
    <ul>
     <li><strong>Slack &amp; ClickUp:</strong> POB-tiered freelancers maintain Slack skill channels for collaboration and ClickUp / POBlancer task tracking. Never upload heavy raw media directly into ClickUp comments; use clean Google Drive or Dropbox share links where requested.</li>
     <li><strong>Payout Schedule:</strong> Platform payouts follow scheduled bi-weekly processing (15th and 30th of every month, requiring client approval at least 3 business days before payout date) alongside verified milestone releases in your dashboard.</li>
    </ul>

    <h2>Section 5: Agreement Document Requirement</h2>
    <p>Applicants requesting a free upgrade to <strong>POB Internally Trained Freelancer</strong> or <strong>POB Experienced Freelancer</strong> must download the Partnership Agreement letter from the <a href="/terms">Terms and Conditions</a> page, sign it, and upload the signed document through the dashboard upgrade application:</p>
    <ul>
     <li><a href="/downloads/Partnership-Agreement-POB-Freelancers.pdf" download>Download: Partnership Agreement POB Freelancers (PDF)</a></li>
     <li><a href="/downloads/Partnership-Agreement-POB-External-Freelancer.pdf" download>Download: Partnership Agreement POB External Freelancer (PDF)</a></li>
    </ul>
   </article>
  </main>
  <PublicFooter/>
 </div>;
}
