import {Suspense} from 'react';
import VerifyEmail from '@/components/VerifyEmail';

export const metadata={title:'Account Approval | POBlancer'};

export default function Page(){
 return <Suspense fallback={<div className="login-layout"><main id="main" className="login-main"><section><span className="eyebrow">Account Verification</span><h2>Verifying Your Email</h2><p className="notice">Please wait…</p></section></main></div>}>
  <VerifyEmail/>
 </Suspense>;
}
