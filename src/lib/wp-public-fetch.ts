import 'server-only';
import { fetchWpArchiveHtml as fetchWpArchiveHtmlImpl } from './wp-archive-fetch.mjs';

export interface WpArchiveFetchOptions {
  compactServiceArchive?: boolean;
  origin: string;
  basePath: string;
  query: URLSearchParams;
  page: string | number;
  extraHeaders?: Record<string, string>;
  retryDelayMs?: number;
  fetchInit?: RequestInit & { next?: { revalidate?: number; tags?: string[] } };
  errorMessage?: string;
  sizeErrorMessage?: string;
  fetcher?: typeof fetch;
}

export async function fetchWpArchiveHtml(opts: WpArchiveFetchOptions): Promise<string> {
  return fetchWpArchiveHtmlImpl(opts);
}
