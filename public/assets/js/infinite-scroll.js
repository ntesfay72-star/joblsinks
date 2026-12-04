/**
 * Infinite scroll with IntersectionObserver and a "Load more" button fallback.
 *   const s = createInfiniteScroll({ sentinel, button, loadMore: async () => hasMore });
 *   s.reset();        // call after (re)rendering page 1 so observation restarts
 *   s.setDone(true);  // when the first page already says there is nothing more
 * The button is only visible when IntersectionObserver is unavailable or a load failed.
 */
export function createInfiniteScroll({ sentinel, button, loadMore, rootMargin = '400px' }) {
  const hasIO = 'IntersectionObserver' in window;
  let busy = false;
  let done = false;
  let failed = false;
  let io = null;

  const sync = () => {
    sentinel.hidden = done;
    button.hidden = done || (hasIO && !failed);
  };

  const rewatch = () => {
    if (!io || done || failed) return;
    io.unobserve(sentinel); // forces a fresh callback if the sentinel is still on screen
    io.observe(sentinel);
  };

  async function run() {
    if (busy || done) return;
    busy = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    try {
      done = !(await loadMore());
      failed = false;
    } catch {
      failed = true; // show the button so the user can retry manually
    } finally {
      busy = false;
      button.disabled = false;
      button.removeAttribute('aria-busy');
      sync();
      rewatch();
    }
  }

  if (hasIO) {
    io = new IntersectionObserver((entries) => {
      if (entries.some((e) => e.isIntersecting)) run();
    }, { rootMargin });
    io.observe(sentinel);
  }
  button.addEventListener('click', run);
  sync();

  return {
    reset() { done = false; failed = false; sync(); rewatch(); },
    setDone(v) { done = !!v; sync(); },
    destroy() { io?.disconnect(); },
  };
}
