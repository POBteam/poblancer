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
    const fallback = buildUrl(1);
    if (opts.compactServiceArchive) fallback.searchParams.set('paged', String(pageNum));
    response = await fetchFn(fallback, reqInit);
  }
  const declared = Number(response.headers.get('content-length'));
  const compact = opts.compactServiceArchive === true;
  const limit = compact ? 8000000 : 2000000;
  if (declared > limit) {
    throw new Error(opts.sizeErrorMessage || opts.errorMessage || 'Response too large.');
  }
  if (!response.ok) {
    throw new Error(opts.errorMessage || 'Unable to load results at this time.');
  }
  if (!compact || !response.body) return await response.text();
  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let bytes = 0;
  let html = '';
  while (true) {
    const {done, value} = await reader.read();
    if (done) break;
    bytes += value.length;
    if (bytes > limit) {
      await reader.cancel();
      throw new Error(opts.sizeErrorMessage);
    }
    html += decoder.decode(value, {stream: true});
  }
  html += decoder.decode();
  return html.replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, '');
}
