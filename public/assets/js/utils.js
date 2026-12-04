import { getUser, getToken, clearSession, setSession, updateStoredUser, api } from '/assets/js/api.js';
import { initI18n, t, applyTranslations, getLanguage, formatAmount, convert, getCurrency } from '/assets/js/i18n.js';

export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];

const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const escapeHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ESC[c]);

export function debounce(fn, ms = 400) {
  let id;
  const d = (...args) => { clearTimeout(id); id = setTimeout(() => fn(...args), ms); };
  d.cancel = () => clearTimeout(id);
  return d;
}

/** Salary in the job's own currency ("40,000 – 70,000 ETB"); `approx` is the same range in the viewer's preferred currency, if it differs. */
export function formatSalaryParts(min, max, code = 'USD') {
  const f = (n) => formatAmount(n, code).replace(new RegExp('\\s?' + code + '\\s?'), '');
  let main;
  if (min && max) main = `${f(min)} – ${f(max)}`;
  else if (min) main = `${f(min)}+`;
  else if (max) main = `≤ ${f(max)}`;
  else return { main: t('jobs.negotiable'), approx: '' };
  main += ` ${code}`;
  let approx = '';
  const pref = getCurrency();
  if (pref !== code) {
    const lo = min ? convert(min, code, pref) : null, hi = max ? convert(max, code, pref) : null;
    if ((min && lo == null) || (max && hi == null)) return { main, approx: '' };
    approx = `≈ ${lo != null && hi != null ? `${formatAmount(lo, pref)} – ${formatAmount(hi, pref)}` : formatAmount(lo ?? hi, pref)}`;
  }
  return { main, approx };
}

export function formatSalary(min, max, code = 'USD') {
  const { main, approx } = formatSalaryParts(min, max, code);
  return approx ? `${main} (${approx})` : main;
}

/** HTML for job cards/details: main range + muted approximate line. */
export function salaryHtml(min, max, code = 'USD') {
  const { main, approx } = formatSalaryParts(min, max, code);
  return `${escapeHtml(main)}${approx ? ` <small class="muted approx" title="${escapeHtml(t('currency.approximate'))}">${escapeHtml(approx)}</small>` : ''}`;
}

export function formatDate(d) {
  if (!d) return '—';
  const date = new Date(String(d).replace(' ', 'T'));
  if (isNaN(date)) return d;
  return date.toLocaleDateString(getLanguage() === 'en' ? 'en-US' : 'en-GB', { year: 'numeric', month: 'short', day: 'numeric' });
}

export function formatDateTime(d) {
  if (!d) return '—';
  const date = new Date(String(d).replace(' ', 'T'));
  if (isNaN(date)) return d;
  return date.toLocaleString(getLanguage() === 'en' ? 'en-US' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' });
}

export function timeAgo(d) {
  const date = new Date(String(d).replace(' ', 'T'));
  if (isNaN(date)) return '';
  const s = Math.round((Date.now() - date.getTime()) / 1000);
  const rtf = new Intl.RelativeTimeFormat(getLanguage() === 'en' ? 'en' : 'en-GB', { numeric: 'auto' });
  if (s < 60) return rtf.format(0, 'second');
  if (s < 3600) return rtf.format(-Math.floor(s / 60), 'minute');
  if (s < 86400) return rtf.format(-Math.floor(s / 3600), 'hour');
  return rtf.format(-Math.floor(s / 86400), 'day');
}

/** Load a third-party script once (jsPDF, QR code). */
export function loadScript(src) {
  return new Promise((resolve, reject) => {
    const existing = document.querySelector(`script[src="${src}"]`);
    if (existing) { existing.dataset.loaded ? resolve() : existing.addEventListener('load', resolve); return; }
    const s = document.createElement('script');
    s.src = src;
    s.onload = () => { s.dataset.loaded = '1'; resolve(); };
    s.onerror = () => reject(new Error('Could not load ' + src));
    document.head.appendChild(s);
  });
}

/* ---------- Toasts ---------- */
export function showToast(msg, type = 'info', ms = 4000) {
  let box = $('.toast-container');
  if (!box) {
    box = document.createElement('div');
    box.className = 'toast-container';
    box.setAttribute('role', 'status');
    box.setAttribute('aria-live', 'polite');
    document.body.appendChild(box);
  }
  const el = document.createElement('div');
  el.className = `toast toast-${type}`;
  el.textContent = msg;
  box.appendChild(el);
  setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .3s'; setTimeout(() => el.remove(), 300); }, ms);
}

/** Translate an ApiError (or anything) into a user-facing string. */
export function errorMessage(err) {
  if (!err) return t('errors.generic');
  if (err.message === 'network') return t('errors.network');
  if (err.status === 429) return t('errors.rateLimited', { s: err.retryAfter || 60 });
  if (err.status === 403 && !err.message) return t('errors.forbidden');
  return err.message || t('errors.generic');
}

document.addEventListener('api:maintenance', () => {
  if (document.querySelector('.maintenance-banner') || location.pathname.startsWith('/admin/')) return;
  const b = document.createElement('div');
  b.className = 'maintenance-banner';
  b.setAttribute('role', 'alert');
  b.innerHTML = `<strong>🛠️ ${escapeHtml(t('maintenance.title'))}</strong> <span>${escapeHtml(t('maintenance.text'))}</span>`;
  document.body.prepend(b);
});

document.addEventListener('api:ratelimit', (e) => {
  showToast(t('errors.rateLimited', { s: e.detail?.retryAfter || 60 }), 'warning', 5000);
});

/* ---------- Skeleton / empty states ---------- */
export function skeletonCards(n = 4) {
  return Array.from({ length: n }, () => `
    <div class="card" aria-hidden="true">
      <div class="skeleton sk-title"></div><div class="skeleton sk-line"></div>
      <div class="skeleton sk-line"></div><div class="skeleton sk-line short"></div>
    </div>`).join('');
}

export function skeletonRows(n = 5, cols = 5) {
  const row = `<tr aria-hidden="true">${Array.from({ length: cols }, () => '<td><div class="skeleton sk-line"></div></td>').join('')}</tr>`;
  return Array.from({ length: n }, () => row).join('');
}

export function emptyState(emoji, titleKey, hintKey, ctaHtml = '') {
  return `<div class="empty"><span class="emoji" aria-hidden="true">${emoji}</span>
    <h3 data-i18n="${titleKey}">${escapeHtml(t(titleKey))}</h3>
    ${hintKey ? `<p data-i18n="${hintKey}">${escapeHtml(t(hintKey))}</p>` : ''}${ctaHtml}</div>`;
}

/* ---------- Lazy images (avatars / logos): data-src + loading="lazy" + IntersectionObserver ---------- */
let imgObserver = null;
export function observeLazy(root = document) {
  const imgs = $$('img[data-src]', root);
  if (!imgs.length) return;
  const load = (img) => { img.src = img.dataset.src; img.removeAttribute('data-src'); img.addEventListener('error', () => img.classList.add('img-broken'), { once: true }); };
  if (!('IntersectionObserver' in window)) { imgs.forEach(load); return; }
  imgObserver ??= new IntersectionObserver((entries) => {
    entries.forEach((e) => { if (e.isIntersecting) { imgObserver.unobserve(e.target); load(e.target); } });
  }, { rootMargin: '200px' });
  imgs.forEach((i) => imgObserver.observe(i));
}

export const avatarUrl = (userId) => `/api/avatar/${userId}`;
export const avatarImg = (userId, cls = 'avatar') => `<img class="${cls}" data-src="${avatarUrl(userId)}" loading="lazy" decoding="async" alt="" width="40" height="40">`;
export function initials(name) { return String(name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase() || '').join('') || '?'; }

/* ---------- Modal ---------- */
export function openModal(html, { onClose } = {}) {
  const prev = document.activeElement;
  const overlay = document.createElement('div');
  overlay.className = 'modal-overlay';
  overlay.innerHTML = `<div class="modal" role="dialog" aria-modal="true">
    <button class="modal-close" type="button" data-i18n-aria-label="common.close" aria-label="${escapeHtml(t('common.close'))}">×</button>${html}</div>`;
  document.body.appendChild(overlay);
  applyTranslations(overlay);
  const close = () => {
    overlay.remove();
    document.removeEventListener('keydown', onKey);
    prev?.focus?.();
    onClose?.();
  };
  const onKey = (e) => {
    if (e.key === 'Escape') close();
    if (e.key === 'Tab') {
      const f = $$('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])', overlay).filter((x) => !x.disabled);
      if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  };
  document.addEventListener('keydown', onKey);
  overlay.addEventListener('click', (e) => { if (e.target === overlay) close(); });
  $('.modal-close', overlay).addEventListener('click', close);
  (overlay.querySelector('input, textarea, select, button:not(.modal-close)') || overlay.querySelector('.modal-close')).focus();
  return { el: overlay, close };
}

/* ---------- Theme ---------- */
export function initTheme() {
  let saved = null;
  try { saved = localStorage.getItem('js_theme'); } catch { /* ignore */ }
  const theme = saved || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  document.documentElement.setAttribute('data-theme', theme);
}
export function toggleTheme() {
  const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
  document.documentElement.setAttribute('data-theme', next);
  try { localStorage.setItem('js_theme', next); } catch { /* ignore */ }
  const b = $('#theme-toggle');
  if (b) b.textContent = next === 'dark' ? '☀️' : '🌙';
  document.dispatchEvent(new CustomEvent('themechange', { detail: { theme: next } }));
}

/* ---------- Impersonation ("Viewing as X — Exit") ---------- */
const BACKUP_KEY = 'js_admin_backup';
export function startImpersonation(token, user) {
  const backup = { token: getToken(), user: getUser() };
  localStorage.setItem(BACKUP_KEY, JSON.stringify(backup));
  setSession(token, user);
}
export async function exitImpersonation() {
  try { await api.post('/admin/impersonation/end', {}, { noRedirect: true, keepCache: true }); } catch { /* audit entry is best-effort */ }
  try {
    const b = JSON.parse(localStorage.getItem(BACKUP_KEY) || 'null');
    localStorage.removeItem(BACKUP_KEY);
    if (b?.token) { setSession(b.token, b.user); location.href = '/admin/users.html'; return; }
  } catch { /* ignore */ }
  clearSession();
  location.href = '/admin/login.html';
}
function renderImpersonationBanner() {
  let b = null;
  try { b = JSON.parse(localStorage.getItem(BACKUP_KEY) || 'null'); } catch { /* ignore */ }
  const user = getUser();
  if (!b || !user) return;
  const bar = document.createElement('div');
  bar.className = 'imp-banner';
  bar.setAttribute('role', 'alert');
  bar.innerHTML = `<span>👤 ${escapeHtml(t('admin.viewingAs', { name: user.name }))}</span>
    <button class="btn btn-sm btn-ghost" type="button" id="imp-exit">${escapeHtml(t('admin.exit'))}</button>`;
  document.body.prepend(bar);
  $('#imp-exit', bar).addEventListener('click', exitImpersonation);
}

/* ---------- Header / footer ---------- */
function navLinks(user) {
  const L = (href, key) => `<a href="${href}" data-i18n="${key}"></a>`;
  const home = L('/index.html', 'nav.home');
  if (!user) return home + L('/login.html', 'nav.login') + `<a class="btn btn-sm" href="/register.html">Employer sign up</a>`;
  const out = `<a href="#" id="logout-link" data-i18n="nav.logout"></a>`;
  if (user.role === 'admin' || user.role === 'superadmin') return home + L('/admin/index.html', 'nav.adminPanel') + out;
  if (user.role === 'employer') {
    return home + L('/employer/my-jobs.html', 'nav.myJobs') + L('/employer/post-job.html', 'nav.postJob') + L('/profile.html', 'nav.profile') + out;
  }
  return home + L('/dashboard.html', 'nav.dashboard') + L('/saved-jobs.html', 'nav.saved') + L('/profile.html', 'nav.profile') + out;
}

function renderHeader() {
  const user = getUser();
  const host = $('#site-header');
  if (!host) return;
  const dark = document.documentElement.getAttribute('data-theme') === 'dark';
  host.className = 'site-header';
  host.innerHTML = `<div class="header-inner">
    <a class="brand" href="/index.html" aria-label="JOB LINKS"><img class="brand-mark" src="/assets/icons/joblinks-mark.png" alt=""><span class="brand-name"><span>JOB</span> LINKS</span></a>
    <div class="header-tools">
      ${user ? '<div id="bell-host"></div>' : ''}
      <button id="theme-toggle" class="icon-btn" type="button" data-i18n-aria-label="a11y.toggleTheme">${dark ? '☀️' : '🌙'}</button>
    </div>
    <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="main-nav" data-i18n-aria-label="a11y.menu">☰</button>
    <nav class="nav" id="main-nav" data-i18n-aria-label="a11y.mainNav">${navLinks(user)}</nav>
  </div>`;
  $('#theme-toggle').addEventListener('click', toggleTheme);
  const mt = $('.menu-toggle', host);
  mt.addEventListener('click', () => {
    const open = $('#main-nav').classList.toggle('open');
    mt.setAttribute('aria-expanded', String(open));
  });
  $('#logout-link')?.addEventListener('click', (e) => {
    e.preventDefault();
    try { localStorage.removeItem(BACKUP_KEY); } catch { /* ignore */ }
    clearSession();
    location.href = '/index.html';
  });
  const path = location.pathname === '/' ? '/index.html' : location.pathname;
  $$('#main-nav a[href]', host).forEach((a) => { if (a.getAttribute('href') === path) a.setAttribute('aria-current', 'page'); });
}

function renderFooter() {
  const f = $('#site-footer');
  if (!f) return;
  f.className = 'site-footer';
  f.innerHTML = `<p>© ${new Date().getFullYear()} <span data-i18n="brand"></span> · <span data-i18n="footer.rights"></span>
    <button id="install-app" class="btn btn-ghost btn-sm hidden" type="button" data-i18n="pwa.install"></button></p>
    <p class="site-credit">Powered by <strong>Dana Software Solutions</strong></p>`;
}

/* ---------- "Please verify your email" banner ---------- */
async function renderVerifyBanner() {
  let user = getUser();
  if (!user || !getToken() || ['admin', 'superadmin'].includes(user.role) || document.body.dataset.page === 'verify-email') return;
  if (window.__publicSettings?.require_email_verification === '0') return;
  if (Number(user.email_verified) !== 0) return;
  try { // the stored copy may be stale (verified in another tab / device)
    const fresh = (await api.get('/profile', { fresh: true, noRedirect: true })).user;
    user = { ...user, email_verified: fresh.email_verified, email: fresh.email };
    updateStoredUser(user);
  } catch { /* keep the stored copy */ }
  if (Number(user.email_verified) !== 0 || document.querySelector('.verify-banner')) return;
  const bar = document.createElement('div');
  bar.className = 'verify-banner';
  bar.setAttribute('role', 'status');
  bar.innerHTML = `<span>✉️ ${escapeHtml(t('verify.banner'))}</span><button class="btn btn-sm" type="button" data-resend>${escapeHtml(t('emailSettings.resend'))}</button>`;
  const btn = bar.querySelector('button');
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try { await api.post('/auth/send-verification', {}); showToast(t('emailSettings.sent'), 'success'); setTimeout(() => { btn.disabled = false; }, 60000); }
    catch (err) { showToast(err.status === 429 ? t('emailSettings.wait') : errorMessage(err), 'error'); setTimeout(() => { btn.disabled = false; }, 15000); }
  });
  document.getElementById('site-header')?.after(bar);
}

/**
 * Common page bootstrap.
 * opts.role: undefined (public) | 'any' | 'seeker' | 'employer'
 * opts.coffee: show floating coffee widget (default true)
 * Feature modules (coffee widget, notifications, feedback, PWA) are loaded with import() only when needed.
 */
export async function initPage({ role, coffee = true } = {}) {
  initTheme();
  const user = getUser();
  if (role) {
    if (!user || !getToken()) {
      location.replace('/login.html?redirect=' + encodeURIComponent(location.pathname + location.search));
      return false;
    }
    if (role !== 'any' && user.role !== role) {
      const home = user.role === 'employer' ? '/employer/my-jobs.html' : (user.role === 'seeker' ? '/dashboard.html' : '/admin/index.html');
      location.replace(home);
      return false;
    }
  }
  renderHeader();
  renderFooter();
  await initI18n();
  renderImpersonationBanner();
  renderVerifyBanner();

  import('/assets/js/pwa.js').then((m) => m.initPwa()).catch(() => {});
  if (user && getToken()) import('/assets/js/notifications.js').then((m) => m.initNotifications($('#bell-host'))).catch(() => {});
  if (coffee) {
    const { initCoffeeWidget } = await import('/assets/js/coffee-widget.js');
    initCoffeeWidget();
    import('/assets/js/feedback.js').then((m) => m.initFeedback()).catch(() => {});
  }
  return true;
}

export { t, applyTranslations, getUser, api };
