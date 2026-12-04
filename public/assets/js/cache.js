// In-memory GET cache with TTL. Used by api.js for /categories, /jobs/{id} and /profile (5 min).
const TTL_MS = 5 * 60 * 1000;
const store = new Map();

export const apiCache = {
  get(key) {
    const hit = store.get(key);
    if (!hit) return undefined;
    if (hit.exp < Date.now()) { store.delete(key); return undefined; }
    return structuredClone(hit.value); // callers mutate results (e.g. job.saved), so hand out copies
  },
  set(key, value, ttl = TTL_MS) {
    store.set(key, { value: structuredClone(value), exp: Date.now() + ttl });
  },
  delete(key) { store.delete(key); },
  clear() { store.clear(); },
  get size() { return store.size; },
};

/** Which GET paths are cached. */
export const isCacheable = (path) => path === '/categories' || path === '/profile' || /^\/jobs\/\d+$/.test(path);
