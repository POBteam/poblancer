import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createHmac } from 'node:crypto';
import { endpoints, allowedPath } from '../src/lib/transport.mjs';
import { verifiedUpdate } from '../src/lib/revalidation.mjs';

test('transport allows onboarding and portfolio-links WP REST endpoints', () => {
  assert.equal(endpoints.has('onboarding'), true);
  assert.equal(endpoints.has('portfolio-links'), true);
  assert.equal(allowedPath(['poblancer', 'v1', 'onboarding']), true);
  assert.equal(allowedPath(['poblancer', 'v1', 'portfolio-links']), true);
});

test('revalidation accepts public-portfolio-links tags alongside video portfolio tags', () => {
  const secret = '0123456789abcdef0123456789abcdef';
  const body = JSON.stringify({ tags: ['public-portfolio-links-10494', 'public-freelancer-profiles'] });
  const ts = String(Math.floor(Date.now() / 1000));
  const sig = createHmac('sha256', secret).update(`${ts}.${body}`).digest('hex');
  const tags = verifiedUpdate(body, ts, sig, secret, Number(ts) * 1000);
  assert.deepEqual(tags, ['public-portfolio-links-10494', 'public-freelancer-profiles']);
});

test('email verification routes and resend login flow exist', () => {
  assert.equal(fs.existsSync('src/app/verify-email/page.tsx'), true);
  assert.equal(fs.existsSync('src/app/approval/page.tsx'), true);
  assert.equal(fs.existsSync('src/app/api/verify-email/route.ts'), true);
  assert.equal(fs.existsSync('src/app/api/resend-verification/route.ts'), true);
  const verifyComp = fs.readFileSync('src/components/VerifyEmail.tsx', 'utf8');
  assert.match(verifyComp, /\/api\/verify-email/);
  assert.match(verifyComp, /\/api\/resend-verification/);
  assert.match(verifyComp, /\/workspace\?verified=1/);
  const loginPage = fs.readFileSync('src/app/login/page.tsx', 'utf8');
  assert.match(loginPage, /pending_verification/);
  assert.match(loginPage, /\/api\/resend-verification/);
});

test('onboarding modal enforces photo/profile, internal QA policy, tier switch, and avoids em-dashes and WordPress copy', () => {
  const modal = fs.readFileSync('src/components/OnboardingModal.tsx', 'utf8');
  assert.match(modal, /role="dialog"/);
  assert.match(modal, /aria-modal="true"/);
  assert.match(modal, /POB Internally Trained Freelancer/);
  assert.match(modal, /POB Experienced Freelancer/);
  assert.match(modal, /mandated to submit/i);
  assert.match(modal, /Quality Assurance team/i);
  assert.match(modal, /Do not include personal contacts/i);
  assert.match(modal, /temporarily suspended/i);
  assert.match(modal, /tierSwitchRequest/);
  assert.match(modal, /cv_attachment_ids/);
  assert.match(modal, /portfolio_links/);
  assert.match(modal, /featured_image_id/);
  assert.match(modal, /poblancer\/v1\/onboarding/);
  assert.match(modal, /first_listing/);
  assert.doesNotMatch(modal, /—/);
  assert.doesNotMatch(modal, /WordPress/i);
  assert.doesNotMatch(modal, /showcase/i);

  const portfolioEditor = fs.readFileSync('src/components/PortfolioLinksEditor.tsx', 'utf8');
  assert.doesNotMatch(portfolioEditor, /—/);
  assert.doesNotMatch(portfolioEditor, /showcase/i);
  assert.match(portfolioEditor, /Quality Assurance/i);

  const editor = fs.readFileSync('src/components/Editor.tsx', 'utf8');
  assert.match(editor, /PortfolioLinksEditor/);
  assert.match(editor, /editor-file-thumb/);

  const registerPage = fs.readFileSync('src/app/register/page.tsx', 'utf8');
  assert.match(registerPage, /initialSchemas/);

  const profile = fs.readFileSync('src/components/public/FreelancerProfile.tsx', 'utf8');
  assert.match(profile, /PublicPortfolioLinks/);
  assert.match(profile, /portfolio\.vetted\s*&&\s*d\.cv\s*!==\s*'#'/);
  assert.match(profile, /PublicVideoPortfolio/);

  const gallery = fs.readFileSync('src/components/public/VideoPortfolioGallery.tsx', 'utf8');
  assert.match(gallery, /sandbox="allow-scripts allow-same-origin allow-presentation"/);
  assert.match(gallery, /facebookEmbedSrc/);
  assert.doesNotMatch(gallery, /view this video on Instagram/i);
  assert.doesNotMatch(gallery, /allow-popups|allow-top-navigation/);

  const linksPhp = fs.readFileSync('backend/poblancer-workspace/portfolio-links.php', 'utf8');
  assert.doesNotMatch(linksPhp, /sync_video_links/);
  assert.match(linksPhp, /if \(!self::is_vetted/);
  const videos = fs.readFileSync('src/components/VideoPortfolioEditor.tsx','utf8');
  assert.doesNotMatch(videos,/type="file"|wp\/v2\/media/);
  assert.match(videos,/Copy link/);
  assert.match(portfolioEditor,/type="file"/);
  assert.match(fs.readFileSync('src/components/Workspace.tsx','utf8'),/data\.onboarding\?\.required&&session&&<OnboardingModal/);

  const videoPhp = fs.readFileSync('backend/poblancer-workspace/video-portfolio.php', 'utf8');
  assert.match(videoPhp, /facebook\.com/);
  assert.doesNotMatch(videoPhp, /_pob_portfolio_vetted/);

  const adminPhp = fs.readFileSync('backend/poblancer-workspace/portfolio-admin.php', 'utf8');
  assert.match(adminPhp, /pob-qa-review/);
  assert.match(adminPhp, /_freelancer_cv_attachment/);
  assert.match(adminPhp, /pob_portfolio_vetted/);

  const noCc = fs.readFileSync('src/components/NoCaptionYouTubeEmbed.tsx', 'utf8');
  assert.match(noCc, /enablejsapi/);
  assert.match(noCc, /unloadModule/);
  assert.match(noCc, /'captions'/);
  assert.match(noCc, /loop:\s*'0'/);
  assert.match(noCc, /requestFullscreen/);
  assert.match(noCc, /playerState === 2 \|\| playerState === 0/);
  assert.match(noCc, /pob-signup-yt-shield/);
  assert.match(fs.readFileSync('src/components/FreelancerWelcomeVideo.tsx', 'utf8'), /NoCaptionYouTubeEmbed/);
  assert.match(fs.readFileSync('src/components/Registration.tsx', 'utf8'), /NoCaptionYouTubeEmbed/);

  const tour = fs.readFileSync('src/components/DashboardTour.tsx', 'utf8');
  assert.match(tour, /suppressAutoLaunch/);

  const workspace = fs.readFileSync('src/components/Workspace.tsx', 'utf8');
  assert.match(workspace, /data\.onboarding\?\.required \? false/);
  assert.match(workspace, /suppressAutoLaunch=\{\!\!data\.onboarding\?\.required\}/);
  assert.match(workspace, /Basic submission for internal review completed/i);

  const css = fs.readFileSync('src/app/globals.css', 'utf8');
  assert.match(css, /\.pob-signup-yt-wrap\.is-playing iframe\s*\{\s*pointer-events:\s*none/s);
  assert.match(css, /\.pob-onboarding-backdrop\s*\{[^}]*z-index:\s*9995/s);
  assert.match(css, /\.pob-onboarding-dialog \.button,[^}]*white-space:\s*normal/s);
  assert.match(css, /\.pob-onboarding-body\s*\{[^}]*overflow-y:\s*auto/s);
  assert.match(css, /\.pob-onboarding-callout\s*>\s*strong/);
});

