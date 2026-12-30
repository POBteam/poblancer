import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { wpPublicHeaders, WP_BROWSER_USER_AGENT } from '../src/lib/public-routes.mjs';
import { fetchWpArchiveHtml } from '../src/lib/wp-archive-fetch.mjs';

test('wpPublicHeaders supplies non-empty browser User-Agent and frontend bridge headers for WordPress requests', () => {
  const headers = wpPublicHeaders('text/html', 'https://poblancer.pob.com.ng');
  assert.equal(headers.Accept, 'text/html');
  assert.equal(headers['User-Agent'], WP_BROWSER_USER_AGENT);
  assert.ok(headers['User-Agent'].includes('Mozilla/5.0'));
  assert.equal(headers.Origin, 'https://pob.com.ng');
  assert.equal(headers.Referer, 'https://pob.com.ng/');
  assert.equal(headers['X-POB-Frontend'], '1');
  assert.equal(headers['X-Forwarded-Proto'], 'https');
});

test('fetchWpArchiveHtml clamps out-of-range page > 1 on 404 to page 1 preserving query params', async () => {
  const calls = [];
  const html = await fetchWpArchiveHtml({
    origin: 'https://poblancer.pob.com.ng',
    basePath: '/services/',
    query: new URLSearchParams('filter-orderby=date'),
    page: '2',
    fetcher: async (url, init) => {
      calls.push({ url: url.toString(), headers: init.headers });
      if (calls.length === 1) {
        return new Response('Not found', { status: 404 });
      }
      return new Response('<main>Showing all 12 results</main>', {
        status: 200,
        headers: { 'content-length': '36' },
      });
    },
  });

  assert.equal(calls.length, 2);
  assert.equal(calls[0].url, 'https://poblancer.pob.com.ng/services/page/2/?filter-orderby=date');
  assert.equal(calls[0].headers['User-Agent'], WP_BROWSER_USER_AGENT);
  assert.equal(calls[1].url, 'https://poblancer.pob.com.ng/services/?filter-orderby=date');
  assert.match(html, /Showing all 12 results/);
});

test('fetchWpArchiveHtml throws without falling back on non-404 errors or oversized responses', async () => {
  await assert.rejects(
    fetchWpArchiveHtml({
      origin: 'https://poblancer.pob.com.ng',
      basePath: '/services/',
      query: new URLSearchParams(),
      page: '2',
      retryDelayMs: 0,
      errorMessage: 'Unable to load service results at this time.',
      fetcher: async () => new Response('Server error', { status: 502 }),
    }),
    /Unable to load service results at this time\./
  );

  await assert.rejects(
    fetchWpArchiveHtml({
      origin: 'https://poblancer.pob.com.ng',
      basePath: '/services/',
      query: new URLSearchParams(),
      page: '1',
      retryDelayMs: 0,
      sizeErrorMessage: 'Unable to display service results. Please refine your search.',
      fetcher: async () => new Response('ok', { status: 200, headers: { 'content-length': '2000001' } }),
    }),
    /Unable to display service results/
  );
});

test('fetchWpArchiveHtml forwards client IP extraHeaders and retries transient upstream 403/503 once', async () => {
  const calls = [];
  const html = await fetchWpArchiveHtml({
    origin: 'https://poblancer.pob.com.ng',
    basePath: '/freelancers/',
    query: new URLSearchParams(),
    page: '1',
    retryDelayMs: 0,
    extraHeaders: { 'X-Real-IP': '102.89.1.5', 'X-Forwarded-For': '102.89.1.5' },
    fetchInit: { next: { revalidate: 300, tags: ['public-freelancers'] } },
    fetcher: async (_url, init) => {
      calls.push({ headers: init.headers, cache: init.cache, next: init.next });
      if (calls.length === 1) return new Response('Forbidden', { status: 403 });
      return new Response('<main>Showing all 6 results</main>', { status: 200, headers: { 'content-length': '35' } });
    },
  });

  assert.equal(calls.length, 2);
  assert.equal(calls[0].headers['X-Real-IP'], '102.89.1.5');
  assert.equal(calls[0].headers['X-Forwarded-For'], '102.89.1.5');
  assert.equal(calls[1].cache, 'no-store');
  assert.equal(calls[1].next, undefined);
  assert.match(html, /Showing all 6 results/);
});

test('Static public directories bypass Cloudflare Worker in both cloudflare.config.ts and wrangler.jsonc', () => {
  const cfConfig = fs.readFileSync('cloudflare.config.ts', 'utf8');
  const wrangler = fs.readFileSync('wrangler.jsonc', 'utf8');
  for (const pattern of ['!/downloads/*', '!/brand/*', '!/pob-favicon.png', '!/service-assets/*', '!/images/*']) {
    assert.ok(cfConfig.includes(pattern), `cloudflare.config.ts missing ${pattern}`);
    assert.ok(wrangler.includes(pattern), `wrangler.jsonc missing ${pattern}`);
  }
});

test('All server-side WordPress public fetchers send wpPublicHeaders', () => {
  for (const file of [
    'src/lib/public-services-server.ts',
    'src/lib/public-freelancers-server.ts',
    'src/lib/public-jobs-server.ts',
    'src/lib/public-projects-server.ts',
    'src/lib/public-employers-server.ts',
    'src/lib/public-info-server.ts',
    'src/lib/public-detail-server.ts',
    'src/app/api/contact/route.ts',
    'src/app/api/feedback/route.ts',
    'src/app/page.tsx',
    'src/app/about-v2/page.tsx',
  ]) {
    const src = fs.readFileSync(file, 'utf8');
    assert.ok(
      src.includes('wpPublicHeaders') || src.includes('fetchWpArchiveHtml'),
      `${file} must send browser-like WP headers`
    );
  }
});
