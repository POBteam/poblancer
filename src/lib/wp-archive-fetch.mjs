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
  const retryDelayMs = typeof opts.retryDelayMs === 'number' ? opts.retryDelayMs : 250;
  const transientStatuses = new Set([403, 429, 502, 503, 504]);
  const buildUrl = (p) => {
    const u = new URL(p > 1 ? `${basePath}page/${p}/` : basePath, opts.origin);
    u.search = opts.query.toString();
    return u;
  };
  const makeInit = (bypassCache = false) => {
    const baseInit = { ...(opts.fetchInit ?? {}) };
    if (bypassCache) {
      delete baseInit.next;
      baseInit.cache = 'no-store';
    }
    return {
      ...baseInit,
      headers: wpPublicHeaders('text/html', opts.origin, opts.extraHeaders ?? {}),
      signal: AbortSignal.timeout(15000),
    };
  };

  const fetchWithRetry = async (url) => {
    let lastErr;
    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const res = await fetchFn(url, makeInit(attempt > 0));
        if (attempt === 0 && transientStatuses.has(res.status)) {
          console.error('[wp-archive-fetch] transient upstream status, retrying', {
            url: url.toString(),
            status: res.status,
          });
          res.body?.cancel?.().catch(() => {});
          if (retryDelayMs > 0) await new Promise((r) => setTimeout(r, retryDelayMs));
          continue;
        }
        return res;
      } catch (err) {
        lastErr = err;
        if (attempt === 0) {
          console.error('[wp-archive-fetch] transient upstream error, retrying', {
            url: url.toString(),
            error: err instanceof Error ? err.message : String(err),
          });
          if (retryDelayMs > 0) await new Promise((r) => setTimeout(r, retryDelayMs));
          continue;
        }
        throw lastErr;
      }
    }
    throw lastErr || new Error(opts.errorMessage || 'Unable to load results at this time.');
  };

  const targetUrl = buildUrl(pageNum);
  let response = await fetchWithRetry(targetUrl);
  if (response.status === 404 && pageNum > 1) {
    response.body?.cancel?.().catch(() => {});
    const fallback = buildUrl(1);
    if (opts.compactServiceArchive) fallback.searchParams.set('paged', String(pageNum));
    response = await fetchWithRetry(fallback);
  }
  const declared = Number(response.headers.get('content-length'));
  const compact = opts.compactServiceArchive === true;
  const limit = compact ? 8000000 : 2000000;
  if (declared > limit) {
    response.body?.cancel?.().catch(() => {});
    throw new Error(opts.sizeErrorMessage || opts.errorMessage || 'Response too large.');
  }
  if (!response.ok) {
    console.error('[wp-archive-fetch] upstream failed', {
      url: targetUrl.toString(),
      status: response.status,
      contentType: response.headers.get('content-type') || '',
    });
    response.body?.cancel?.().catch(() => {});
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
