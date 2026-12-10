import { wpPublicHeaders } from './public-routes.mjs';

/**
 * Fetch a paginated WordPress public archive page with browser-like headers
 * (avoiding origin 403 blocks on empty User-Agent) and safe page-1 fallback
 * when a requested page number exceeds available results.
 * @param {object} opts
 */
export async function fetchWpArchiveHtml(opts) {
  const fetchFn = opts.fetcher ?? fetch;
  const basePath = opts.basePath.endsWith('/') ? opts.basePath : `${opts.basePath}/`;
  const pageNum = Number(opts.page) || 1;
  const buildUrl = (p) => {
    const u = new URL(p > 1 ? `${basePath}page/${p}/` : basePath, opts.origin);
    u.search = opts.query.toString();
    return u;
  };
  const reqInit = {
    ...(opts.fetchInit ?? {}),
    headers: wpPublicHeaders('text/html', opts.origin),
    signal: AbortSignal.timeout(15000),
  };

  let response = await fetchFn(buildUrl(pageNum), reqInit);
  if (response.status === 404 && pageNum > 1) {
    response.body?.cancel?.().catch(() => {});
    response = await fetchFn(buildUrl(1), reqInit);
  }
  const declared = Number(response.headers.get('content-length'));
  if (declared > 2000000) {
    throw new Error(opts.sizeErrorMessage || opts.errorMessage || 'Response too large.');
  }
  if (!response.ok) {
    throw new Error(opts.errorMessage || 'Unable to load results at this time.');
  }
  return await response.text();
}
