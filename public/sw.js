/* Service worker. Bump CACHE_VERSION on every deploy that changes static assets. */
const CACHE_VERSION = 'v4-3';
const STATIC = `static-${CACHE_VERSION}`;
const API = `api-${CACHE_VERSION}`;
const PRECACHE = ['/offline.html', '/assets/css/style.css', '/assets/js/utils.js', '/assets/js/api.js', '/assets/js/i18n.js', '/assets/locales/en.json', '/assets/js/bottom-sheet.js', '/assets/js/tabs.js', '/assets/js/filters.js', '/assets/css/bottom-sheet.css', '/assets/css/tabs.css', '/assets/css/filters.css'];
const DEV = ['localhost', '127.0.0.1'].includes(self.location.hostname);
const PUBLIC_API = /^\/api\/(jobs(\/\d+)?|categories|settings|jobs\/suggest)(\?|$)/;

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(STATIC).then((c) => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => ![STATIC, API].includes(k)).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});

async function networkFirst(req, name) {
  try {
    const res = await fetch(req);
    if (res.ok) (await caches.open(name)).put(req, res.clone());
    return res;
  } catch (err) {
    const hit = await caches.match(req);
    if (hit) return hit;
    throw err;
  }
}
async function cacheFirst(req) {
  const hit = await caches.match(req);
  if (hit) return hit;
  const res = await fetch(req);
  if (res.ok) (await caches.open(STATIC)).put(req, res.clone());
  return res;
}

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.startsWith('/admin') || url.pathname.startsWith('/api/admin')) return; // never cache admin
  if (req.headers.get('Authorization')) return; // never cache per-user data

  if (url.pathname.startsWith('/api/')) {
    if (PUBLIC_API.test(url.pathname + url.search)) e.respondWith(networkFirst(req, API));
    return;
  }
  if (req.mode === 'navigate') {
    e.respondWith(networkFirst(req, STATIC).catch(() => caches.match('/offline.html')));
    return;
  }
  if (/\.(css|js|json|png|svg|woff2?)$/.test(url.pathname)) {
    e.respondWith(DEV ? networkFirst(req, STATIC) : cacheFirst(req));
  }
});
