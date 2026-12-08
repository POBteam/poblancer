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

test('onboarding modal enforces photo/profile and includes freelancer CV + 3 portfolio showcase guidance', () => {
  const modal = fs.readFileSync('src/components/OnboardingModal.tsx', 'utf8');
  assert.match(modal, /role="dialog"/);
  assert.match(modal, /aria-modal="true"/);
  assert.match(modal, /POB Freelancers/i);
  assert.match(modal, /mandated to show/i);
  assert.match(modal, /cv_attachment_ids/);
  assert.match(modal, /portfolio_links/);
  assert.match(modal, /featured_image_id/);
  assert.match(modal, /poblancer\/v1\/onboarding/);
  assert.match(modal, /first_listing/);

  const editor = fs.readFileSync('src/components/Editor.tsx', 'utf8');
  assert.match(editor, /PortfolioLinksEditor/);

  const profile = fs.readFileSync('src/components/public/FreelancerProfile.tsx', 'utf8');
  assert.match(profile, /PublicPortfolioLinks/);

  const tour = fs.readFileSync('src/components/DashboardTour.tsx', 'utf8');
  assert.match(tour, /suppressAutoLaunch/);

  const workspace = fs.readFileSync('src/components/Workspace.tsx', 'utf8');
  assert.match(workspace, /data\.onboarding\?\.required \? false/);
  assert.match(workspace, /suppressAutoLaunch=\{\!\!data\.onboarding\?\.required\}/);

  const css = fs.readFileSync('src/app/globals.css', 'utf8');
  assert.match(css, /\.pob-onboarding-backdrop\{[^}]*z-index:9995/);
  assert.match(css, /\.pob-onboarding-dialog \.button,[^}]*white-space:normal/);
  assert.match(css, /\.pob-onboarding-body\{[^}]*overflow-y:auto/);
});
