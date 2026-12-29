import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { endpoints, allowedPath } from '../src/lib/transport.mjs';
import { dashboardHash } from '../src/lib/link-bridge.mjs';

test('transport allows consultancy endpoints without breaking existing endpoints', () => {
  for (const ep of [
    'consultancy',
    'consultancy/slots',
    'consultancy/availability',
    'consultancy/gig',
    'consultancy/checkout',
    'consultancy/admin',
    'consultancy/public-config',
  ]) {
    assert.ok(endpoints.has(ep), `Expected endpoint "${ep}" in transport.mjs`);
    assert.equal(allowedPath(['poblancer', 'v1', ...ep.split('/')]), true);
  }
  assert.equal(allowedPath(['poblancer', 'v1', 'unknown-endpoint']), false);
});

test('link-bridge routes consultancy/consultations paths cleanly into #consultations', () => {
  assert.equal(dashboardHash('https://poblancer.pob.com.ng/pob-workspace/#consultations', 'https://poblancer.pob.com.ng'), '#consultations');
  assert.equal(dashboardHash('https://poblancer.pob.com.ng/consultations/', 'https://poblancer.pob.com.ng'), '#consultations');
  assert.equal(dashboardHash('https://poblancer.pob.com.ng/consultancy/', 'https://poblancer.pob.com.ng'), '#consultations');
});

test('frontend consultancy components obey clean copy rules (no WordPress mentions, no em-dashes)', () => {
  const files = [
    '../src/components/Consultations.tsx',
    '../src/components/ConsultancyGigEditor.tsx',
    '../src/components/public/ConsultancyPublic.tsx',
    '../src/app/api/public/consultancy/route.ts',
    '../src/app/api/public/consultancy/slots/route.ts',
  ];
  for (const rel of files) {
    const src = fs.readFileSync(new URL(rel, import.meta.url), 'utf8');
    assert.equal(src.includes('—'), false, `${rel} must not contain em-dash (—)`);
    assert.equal(/\bwordpress\b/i.test(src), false, `${rel} must not mention WordPress to frontend users`);
  }
});

test('dashboard, gig editor, public profiles, and ordinary service checkout preserve existing UX while adding Calls & Consultations', () => {
  const workspace = fs.readFileSync(new URL('../src/components/Workspace.tsx', import.meta.url), 'utf8');
  assert.ok(workspace.includes("label:'Calls & Consultations',route:'consultations'"));
  assert.ok(workspace.includes('<Consultations '));

  const editor = fs.readFileSync(new URL('../src/components/Editor.tsx', import.meta.url), 'utf8');
  assert.ok(editor.includes('<ConsultancyGigEditor '));

  const detailInteractive = fs.readFileSync(new URL('../src/components/public/DetailInteractive.tsx', import.meta.url), 'utf8');
  assert.ok(detailInteractive.includes('<BookConsultancyWidget '));
  assert.ok(detailInteractive.includes('<ServicePurchase '));

  const profile = fs.readFileSync(new URL('../src/components/public/FreelancerProfile.tsx', import.meta.url), 'utf8');
  assert.ok(profile.includes('<RequestCallButton '));
  assert.ok(profile.includes('action="message"'));

  const listing = fs.readFileSync(new URL('../src/components/public/ListingDetail.tsx', import.meta.url), 'utf8');
  assert.ok(listing.includes('<RequestCallButton '));
  assert.ok(listing.includes('<BookConsultancyWidget '));
  assert.ok(listing.includes('action="message"'));

  const checkout = fs.readFileSync(new URL('../src/app/checkout/page.tsx', import.meta.url), 'utf8');
  assert.ok(checkout.includes('/workspace#consultations'));

  const tour = fs.readFileSync(new URL('../src/components/DashboardTour.tsx', import.meta.url), 'utf8');
  assert.ok(tour.includes('Calls & Consultations Booking'));
  assert.ok(tour.includes('Calls & Consultancy Appointments'));
});

test('backend plugin preserves modularity hooks, Africa/Lagos default TZ, 60m expiry, and WC safety guards', () => {
  const core = fs.readFileSync(new URL('../backend/pob-consultancy-booking/includes/class-pob-cb-core.php', import.meta.url), 'utf8');
  const wc = fs.readFileSync(new URL('../backend/pob-consultancy-booking/includes/class-pob-cb-woocommerce.php', import.meta.url), 'utf8');
  const schema = fs.readFileSync(new URL('../backend/pob-consultancy-booking/includes/class-pob-cb-schema.php', import.meta.url), 'utf8');
  const rest = fs.readFileSync(new URL('../backend/pob-consultancy-booking/includes/class-pob-cb-rest.php', import.meta.url), 'utf8');
  const admin = fs.readFileSync(new URL('../backend/pob-consultancy-booking/includes/class-pob-cb-admin.php', import.meta.url), 'utf8');

  assert.ok(core.includes("const DEFAULT_TZ = 'Africa/Lagos'"));
  assert.ok(core.includes("apply_filters('pob_consultancy_metrics'"));
  assert.ok(core.includes("do_action('pob_consultancy_booking_confirmed'"));
  assert.ok(core.includes("do_action('pob_consultancy_after_status_change'"));
  assert.ok(wc.includes('late_payment_conflict'));
  assert.ok(wc.includes("'payment_type'            => 'hiring_service'"));
  assert.ok(schema.includes('OPTION_EXPIRY_MINS, 60'));
  assert.ok(rest.includes('has_slot_conflict') && rest.includes("force_confirm"));
  assert.ok(admin.includes('Late-Payment Conflict Requires Staff Resolution') && admin.includes('Confirm Blocked (Slot Conflict)'));
});
