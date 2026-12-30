import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { endpoints, allowedPath } from '../src/lib/transport.mjs';
import { dashboardHash } from '../src/lib/link-bridge.mjs';

test('transport allows community endpoints and link-bridge maps #community cleanly', () => {
  for (const ep of [
    'community/my',
    'community/membership',
    'community/invitations',
    'community/admin',
    'community/ai',
    'community/public',
    'community/badges',
  ]) {
    assert.ok(endpoints.has(ep), `Expected ${ep} in transport.mjs`);
    assert.equal(allowedPath(['poblancer', 'v1', ...ep.split('/')]), true);
  }
  assert.equal(dashboardHash('https://poblancer.pob.com.ng/pob-workspace/#community', 'https://poblancer.pob.com.ng'), '#community');
  assert.equal(dashboardHash('https://poblancer.pob.com.ng/my-community/', 'https://poblancer.pob.com.ng'), '#community');
});

test('frontend community components obey clean customer copy rules (no WordPress mentions, no em-dashes)', () => {
  const files = [
    '../src/components/MyCommunity.tsx',
    '../src/components/public/CommunityBadges.tsx',
    '../src/app/communities/page.tsx',
    '../src/app/communities/[slug]/page.tsx',
    '../src/app/api/public/community/route.ts',
    '../src/app/api/public/community/badges/route.ts',
  ];
  for (const rel of files) {
    const src = fs.readFileSync(new URL(rel, import.meta.url), 'utf8');
    assert.equal(src.includes('—'), false, `${rel} must not contain em-dash (—)`);
    assert.equal(/\bwordpress\b/i.test(src), false, `${rel} must not mention WordPress to frontend users`);
  }
});

test('React UI wires MyCommunity, badges, directory, community filter, registration invite, and tour cleanly', () => {
  const workspace = fs.readFileSync(new URL('../src/components/Workspace.tsx', import.meta.url), 'utf8');
  assert.ok(workspace.includes("label:'My Community',route:'community'"));
  assert.ok(workspace.includes('<MyCommunity '));

  const reg = fs.readFileSync(new URL('../src/components/Registration.tsx', import.meta.url), 'utf8');
  assert.ok(reg.includes('pob_community_invite'));
  assert.ok(reg.includes('pob_confirm_community_affiliation'));
  assert.ok(reg.includes('pob_confirm_verified_training'));

  const commDash = fs.readFileSync(new URL('../src/components/MyCommunity.tsx', import.meta.url), 'utf8');
  assert.ok(commDash.includes('send_invite_email'));
  assert.ok(commDash.includes('Download Links CSV'));

  const prof = fs.readFileSync(new URL('../src/components/public/FreelancerProfile.tsx', import.meta.url), 'utf8');
  assert.ok(prof.includes('<CommunityBadges '));

  const detail = fs.readFileSync(new URL('../src/components/public/ListingDetail.tsx', import.meta.url), 'utf8');
  assert.ok(detail.includes('<CommunityBadges '));

  const freelancers = fs.readFileSync(new URL('../src/components/public/FreelancersBrowser.tsx', import.meta.url), 'utf8');
  assert.ok(freelancers.includes('All Communities'));
  assert.ok(freelancers.includes('/communities/'));
  assert.ok(freelancers.includes('<BadgeStrip '));

  const tour = fs.readFileSync(new URL('../src/components/DashboardTour.tsx', import.meta.url), 'utf8');
  assert.ok(tour.includes('My Community & Affiliation Badges'));
});

test('backend Exclusive Community plugin preserves tiers, consultancy privacy, AI governance guards, and audit trail', () => {
  const core = fs.readFileSync(new URL('../backend/pob-exclusive-community/includes/class-pob-ec-core.php', import.meta.url), 'utf8');
  const rest = fs.readFileSync(new URL('../backend/pob-exclusive-community/includes/class-pob-ec-rest.php', import.meta.url), 'utf8');
  const schema = fs.readFileSync(new URL('../backend/pob-exclusive-community/includes/class-pob-ec-schema.php', import.meta.url), 'utf8');

  assert.ok(core.includes('POB Internally Trained Freelancer'));
  assert.ok(core.includes('POB Experienced Freelancer'));
  assert.ok(core.includes('Rising Talent Freelancer'));
  assert.ok(core.includes('Independent Freelancer'));
  assert.ok(core.includes('reclassify_rising_talent'));
  assert.ok(core.includes('POB_Consultancy_Booking::get_freelancer_metrics'));
  assert.ok(core.includes('Community Member'));
  assert.ok(rest.includes('pob_ec_ai_guard'));
  assert.ok(rest.includes('is_dedicated_ai_actor'));
  assert.ok(rest.includes('recommend_mentorship'));
  assert.ok(rest.includes('send_invite_email'));
  assert.ok(rest.includes('total_pages'));
  assert.ok(core.includes('send_student_invitation_email'));
  assert.ok(schema.includes("ai@pob.com.ng"));
});
