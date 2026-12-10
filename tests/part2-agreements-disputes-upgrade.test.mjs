import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { endpoints, allowedPath } from '../src/lib/transport.mjs';
import { dashboardHash } from '../src/lib/link-bridge.mjs';
import { publicReactLink } from '../src/lib/public-routes.mjs';

test('Transport allowlist and link bridge cover Part 2 agreements, splits, disputes, reports, support replies, and upgrades', () => {
  for (const ep of ['agreements', 'agreements/pay', 'agreements/splits', 'disputes', 'reports', 'upgrade-application', 'support/messages']) {
    assert.ok(endpoints.has(ep), `Transport endpoints must allow ${ep}`);
    assert.ok(allowedPath(['poblancer', 'v1', ...ep.split('/')]), `allowedPath must permit ${ep}`);
  }
  for (const [slug, expected] of [
    ['agreements', '#agreements'],
    ['disputes', '#disputes'],
    ['my-disputes', '#disputes'],
    ['reports', '#reports'],
    ['upgrade', '#upgrade'],
  ]) {
    assert.equal(dashboardHash(`https://poblancer.pob.com.ng/${slug}/`, 'https://poblancer.pob.com.ng'), expected);
  }
});

test('Agreement PDF downloads are bypassed cleanly in wrangler config and linked in public routes', () => {
  const wrangler = fs.readFileSync('wrangler.jsonc', 'utf8');
  assert.match(wrangler, /!\/downloads\/\*/);
  assert.ok(fs.existsSync('public/downloads/Partnership-Agreement-POB-Freelancers.pdf'));
  assert.ok(fs.existsSync('public/downloads/Partnership-Agreement-POB-External-Freelancer.pdf'));
  assert.equal(
    publicReactLink('https://princesageonlinebranding.com/wp-content/uploads/2026/05/Partnership-Agreement-POB-Freelancers.pdf', 'https://poblancer.pob.com.ng'),
    '/downloads/Partnership-Agreement-POB-Freelancers.pdf'
  );
  assert.equal(publicReactLink('/work-ethics/', 'https://poblancer.pob.com.ng'), '/work-ethics/');
});

test('Backend PHP contracts enforce proposal workflow, server-side math, idempotent gateways, splits, dispute freezes, separate reports, and upgrade checks', () => {
  const core = fs.readFileSync('backend/poblancer-workspace/projects-core.php', 'utf8');
  const api = fs.readFileSync('backend/poblancer-workspace/projects-api.php', 'utf8');
  const admin = fs.readFileSync('backend/poblancer-workspace/projects-admin.php', 'utf8');
  const commerce = fs.readFileSync('backend/poblancer-workspace/commerce.php', 'utf8');
  const acctTools = fs.readFileSync('backend/poblancer-workspace/account-tools.php', 'utf8');

  // Proposal creation, negotiation, revision, dual-approval amendment
  for (const act of ['save_proposal', 'send_proposal', 'accept_proposal', 'reject_proposal', 'request_changes', 'propose_amendment', 'approve_amendment', 'submit_milestone', 'request_milestone_revision', 'approve_milestone', 'request_next_payment']) {
    assert.ok(api.includes(`'${act}'`), `Agreements API must support ${act}`);
  }

  // Upfront + milestone payment verification, idempotency, Paystack/PayPal/BACS dynamic gateways
  assert.ok(core.includes('woocommerce_payment_complete'));
  assert.ok(core.includes('verify_paystack_order_server'));
  assert.ok(core.includes('idempotency_key'));
  assert.ok(core.includes('GET_LOCK'));
  assert.ok(core.includes('pob_dispute_freeze'));
  assert.ok(core.includes('pob_over_allocated'));
  assert.ok(!commerce.includes("if($g->id==='bacs')$gateways[]"));

  // Withdrawal blocks frozen disputed balances
  assert.ok(acctTools.includes('frozen_user_cents'));

  // Splits block unilateral changes & over-allocation
  assert.ok(api.includes('pob_over_allocated'));
  assert.ok(api.includes('Accepted collaborator terms cannot be overwritten unilaterally'));

  // Disputes open to all tiers + internal notes hidden + reports separate
  assert.ok(!api.includes("is_pob_eligible_tier($uid)) {\n            // dispute"));
  assert.ok(api.includes('is_internal_note = 0'));
  assert.ok(api.includes("register_rest_route('poblancer/v1', '/reports'"));

  // Free upgrade mandates ethics + terms + signed document upload and requires admin approval
  assert.ok(api.includes('work_ethics_agreed'));
  assert.ok(api.includes('terms_agreed'));
  assert.ok(api.includes('pob_signed_required'));
  assert.ok(admin.includes("manage_options"));
  assert.ok(admin.includes('_freelancer_freelancer_type'));
  assert.ok(admin.includes('support_reply'));
});

test('React UI enforces clean customer copy (no em-dashes or WordPress mentions) and updates Workspace, Checkout, Freelancer cards, and Tour', () => {
  const files = [
    'src/components/Agreements.tsx',
    'src/components/DisputesReports.tsx',
    'src/components/UpgradeApplication.tsx',
    'src/components/SupportMessagesPanel.tsx',
    'src/app/work-ethics/page.tsx',
  ];
  for (const f of files) {
    const txt = fs.readFileSync(f, 'utf8');
    assert.ok(!txt.includes('—'), `Em-dash found in ${f}`);
    assert.ok(!/wordpress/i.test(txt), `WordPress mention found in customer UI ${f}`);
  }

  const ws = fs.readFileSync('src/components/Workspace.tsx', 'utf8');
  for (const key of ['agreements', 'disputes', 'reports', 'upgrade', 'upgrade_eligible']) {
    assert.ok(ws.includes(key), `Workspace must integrate ${key}`);
  }

  const checkout = fs.readFileSync('src/app/checkout/page.tsx', 'utf8');
  assert.ok(checkout.includes("action:'verify_order'"));
  assert.ok(checkout.includes("g.mode==='test'"));

  const fb = fs.readFileSync('src/components/public/FreelancersBrowser.tsx', 'utf8');
  assert.ok(fb.includes('PublicAction') && fb.includes('action="message"'));

  const tour = fs.readFileSync('src/components/DashboardTour.tsx', 'utf8');
  assert.ok(tour.includes('Custom Project Proposals & Milestones'));
  assert.ok(tour.includes('Free Tier Upgrade for Collaboration'));
  assert.ok(tour.includes('Custom Agreements & Milestone Payments'));
  assert.ok(tour.includes('Disputes & User Reporting'));
});
