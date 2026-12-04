// Fetch wrapper: JWT, JSON errors, 401 redirect, GET cache, retry with back-off,
// 429 / Retry-After handling and CSRF double-submit for /admin writes.
import { apiCache, isCacheable } from '/assets/js/cache.js';

const BASE = '/api';
const TOKEN_KEY = 'js_token';
const USER_KEY = 'js_user';

export { apiCache };

export class ApiError extends Error {
  constructor(message, status, fields = {}, retryAfter = 0, code = null) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.fields = fields;
    this.retryAfter = retryAfter;
    this.code = code;
  }
}

export const getToken = () => { try { return localStorage.getItem(TOKEN_KEY); } catch { return null; } };
export const getUser = () => {
  try { return JSON.parse(localStorage.getItem(USER_KEY) || 'null'); } catch { return null; }
};
export function setSession(token, user) {
  localStorage.setItem(TOKEN_KEY, token);
  localStorage.setItem(USER_KEY, JSON.stringify(user));
  apiCache.clear(); // cached responses belong to the previous identity
}
export function updateStoredUser(user) {
  localStorage.setItem(USER_KEY, JSON.stringify(user));
}
export function clearSession() {
  localStorage.removeItem(TOKEN_KEY);
  localStorage.removeItem(USER_KEY);
  apiCache.clear();
}

/** Decode the JWT payload (no verification — the server verifies). */
export function tokenInfo(token = getToken()) {
  try {
    const p = JSON.parse(atob(token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/')));
    return p;
  } catch { return null; }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function loginUrl() {
  const here = location.pathname + location.search;
  const page = location.pathname.startsWith('/admin/') ? '/admin/login.html' : '/login.html';
  return page + '?redirect=' + encodeURIComponent(here);
}

const csrfCookie = () => (document.cookie.match(/(?:^|;\s*)csrf_token=([a-f0-9]{64})/) || [])[1] || null;
async function ensureCsrf(force = false) {
  let t = force ? null : csrfCookie();
  if (!t) {
    const r = await fetch(`${BASE}/admin/csrf`, { credentials: 'same-origin' });
    t = (await r.json()).token;
  }
  return t;
}

/**
 * opts: method, body (object|FormData), soft (retry anonymously on 401), noRedirect (don't bounce
 * to login on 401), raw (return the Response), fresh (skip the GET cache), prefetch (warm the cache,
 * never redirect/throw loudly), keepCache (don't clear the cache after a mutation)
 */
async function request(path, opts = {}) {
  const { method = 'GET', body, soft = false, noRedirect = false, raw = false, fresh = false, keepCache = false } = opts;
  const verb = method.toUpperCase();

  const cacheKey = verb === 'GET' && !fresh && !raw && isCacheable(path) ? path : null;
  if (cacheKey) {
    const hit = apiCache.get(cacheKey);
    if (hit !== undefined) return hit;
  }

  const isAdminWrite = verb !== 'GET' && path.startsWith('/admin/') && path !== '/admin/login';
  let payload;
  const baseHeaders = { Accept: 'application/json' };
  if (body instanceof FormData) payload = body;
  else if (body !== undefined) {
    baseHeaders['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }

  let attempt = 0;
  let rateRetried = false;
  let csrfRetried = false;
  const token = getToken();

  for (;;) {
    const headers = { ...baseHeaders };
    if (token && !opts._anon) headers.Authorization = `Bearer ${token}`;
    if (isAdminWrite) headers['X-CSRF-Token'] = await ensureCsrf(csrfRetried);

    let res;
    try {
      res = await fetch(BASE + path, { method: verb, headers, body: payload, credentials: 'same-origin' });
    } catch {
      if (verb === 'GET' && attempt < 2) { await sleep(400 * 2 ** attempt++); continue; }
      throw new ApiError('network', 0);
    }

    // Transient server errors: retry idempotent requests with exponential back-off
    if ([502, 503, 504].includes(res.status) && verb === 'GET' && attempt < 2) {
      await sleep(400 * 2 ** attempt++);
      continue;
    }

    // Rate limited: honour Retry-After (wait once if short), otherwise surface it
    if (res.status === 429) {
      const wait = Number(res.headers.get('Retry-After') || 0);
      document.dispatchEvent(new CustomEvent('api:ratelimit', { detail: { retryAfter: wait } }));
      if (!rateRetried && wait > 0 && wait <= 10) {
        rateRetried = true;
        await sleep(wait * 1000 + 150);
        continue;
      }
      let msg = 'Too many requests';
      try { msg = (await res.json()).error || msg; } catch { /* ignore */ }
      throw new ApiError(msg, 429, {}, wait);
    }

    if (res.status === 401) {
      if (soft) { clearSession(); return request(path, { ...opts, _anon: true }); }
      if (!noRedirect && token) {
        clearSession();
        location.href = loginUrl();
        throw new ApiError('Session expired', 401);
      }
    }

    if (isAdminWrite && res.status === 403 && !csrfRetried) {
      let msg = '';
      try { msg = (await res.clone().json()).error || ''; } catch { /* ignore */ }
      if (msg.includes('CSRF')) { csrfRetried = true; continue; }
    }

    if (raw) return res;

    let data = null;
    try { data = await res.json(); } catch { /* empty body */ }
    if (!res.ok) {
      if (res.status === 503 && data?.maintenance) document.dispatchEvent(new CustomEvent('api:maintenance'));
      throw new ApiError(data?.error || 'Request failed', res.status, data?.fields || {}, 0, data?.code || null);
    }
    // A 2xx response with an empty body is not a valid API payload. Return a
    // predictable object so callers never crash while reading response.data.
    if (data === null) {
      if (verb === 'GET') throw new ApiError('The server returned an empty response. Please retry.', res.status);
      data = {};
    }

    if (cacheKey) apiCache.set(cacheKey, data);
    if (verb !== 'GET' && !keepCache) apiCache.clear(); // any mutation invalidates cached reads
    return data;
  }
}

export const api = {
  get: (p, o) => request(p, o),
  post: (p, body, o) => request(p, { ...o, method: 'POST', body }),
  put: (p, body, o) => request(p, { ...o, method: 'PUT', body }),
  patch: (p, body, o) => request(p, { ...o, method: 'PATCH', body }),
  del: (p, o) => request(p, { ...o, method: 'DELETE' }),
  upload: (p, formData, o) => request(p, { ...o, method: 'POST', body: formData }),
};

/** Fetch an authorised file as a Blob (used for downloads and the inline PDF preview). */
export async function fetchBlob(path, method = 'GET') {
  const res = await request(path, { raw: true, method });
  if (!res.ok) {
    let msg = 'Download failed';
    try { msg = (await res.json()).error || msg; } catch { /* ignore */ }
    throw new ApiError(msg, res.status);
  }
  const cd = res.headers.get('Content-Disposition') || '';
  const m = /filename="([^"]+)"/.exec(cd);
  return { blob: await res.blob(), filename: m ? m[1] : null };
}

/** Download a protected file through the API (sends the Authorization header). */
export async function downloadFile(path, fallbackName = 'resume', method = 'GET') {
  const { blob, filename } = await fetchBlob(path, method);
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename || fallbackName;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}
