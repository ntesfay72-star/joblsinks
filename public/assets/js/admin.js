// Admin panel entry point: auth guard, layout (sidebar/topbar), token refresh, then lazy-loads the page module.
import { api, getUser, getToken, setSession, clearSession, tokenInfo } from '/assets/js/api.js';
import { initTheme, toggleTheme, $, $$, escapeHtml, showToast, errorMessage } from '/assets/js/utils.js';
import { initI18n, applyTranslations, t } from '/assets/js/i18n.js';
import { roleBadge } from '/assets/js/admin-ui.js';

const page = document.body.dataset.page;
const SUPER_ONLY = new Set(['admins', 'settings', 'backup', 'currencies', 'analytics']);
const NAV = [
  ['index', '📊', 'admin.nav.dashboard'], ['users', '👥', 'admin.nav.users'], ['jobs', '💼', 'admin.nav.jobs'],
  ['reports', '🚩', 'admin.nav.reports'], ['categories', '🗂️', 'admin.nav.categories'], ['donations', '☕', 'admin.nav.donations'],
  ['feedback', '💬', 'admin.nav.feedback'], ['audit-logs', '📜', 'admin.nav.audit'],
  ['analytics', '📈', 'admin.nav.analytics'], ['currencies', '💱', 'admin.nav.currencies'],
  ['email-health', '✉️', 'admin.nav.emailHealth'], ['system-health', '🩺', 'admin.nav.systemHealth'],
  ['admins', '🛡️', 'admin.nav.admins'], ['settings', '⚙️', 'admin.nav.settings'], ['backup', '💾', 'admin.nav.backup'],
];
const MODULES = {
  login: 'login', index: 'dashboard', users: 'users', jobs: 'jobs', reports: 'reports', categories: 'categories',
  donations: 'donations', feedback: 'feedback', 'audit-logs': 'audit', admins: 'admins', settings: 'settings', backup: 'backup',
  analytics: 'analytics', currencies: 'currencies', 'email-health': 'email-health', 'system-health': 'system-health',
};

initTheme();

/** Keep the 2-hour admin session alive: refresh when < 20 min are left. */
async function refreshIfNeeded() {
  const info = tokenInfo();
  if (!info?.exp) return;
  const left = info.exp - Date.now() / 1000;
  if (left <= 0) { clearSession(); location.href = '/admin/login.html'; return; }
  if (left < 20 * 60) {
    try {
      const res = await api.post('/admin/refresh', {}, { keepCache: true });
      setSession(res.token, res.user);
    } catch { /* the 401 handler redirects when truly expired */ }
  }
}

function layout(user) {
  const links = NAV.filter(([k]) => user.role === 'superadmin' || !SUPER_ONLY.has(k))
    .map(([k, icon, key]) => `<a href="/admin/${k}.html" ${k === page ? 'aria-current="page"' : ''}><span aria-hidden="true">${icon}</span> <span data-i18n="${key}"></span></a>`).join('');
  $('#admin-sidebar').innerHTML = `<a class="admin-brand" href="/admin/index.html">👑 <span data-i18n="admin.title"></span></a>
    <nav aria-label="Admin">${links}</nav>
    <a class="back-site" href="/index.html" data-i18n="admin.backToSite"></a>`;
  $('#admin-topbar').innerHTML = `<button class="icon-btn menu-btn" type="button" id="side-toggle" aria-label="Menu">☰</button>
    <div class="header-tools"><span class="who">${escapeHtml(user.name)} ${roleBadge(user.role)}</span>
      <button id="theme-toggle" class="icon-btn" type="button" data-i18n-aria-label="a11y.toggleTheme">${document.documentElement.dataset.theme === 'dark' ? '☀️' : '🌙'}</button>
      <button id="admin-logout" class="btn btn-ghost btn-sm" type="button" data-i18n="nav.logout"></button></div>`;
  $('#theme-toggle').addEventListener('click', toggleTheme);
  $('#side-toggle').addEventListener('click', () => $('#admin-sidebar').classList.toggle('open'));
  $('#admin-logout').addEventListener('click', () => { clearSession(); location.href = '/admin/login.html'; });
}

async function main() {
  const user = getUser();
  const isAdmin = user && getToken() && ['admin', 'superadmin'].includes(user.role);

  if (page === 'login') {
    if (isAdmin) { location.replace('/admin/index.html'); return; }
  } else {
    if (!isAdmin) { location.replace('/admin/login.html?redirect=' + encodeURIComponent(location.pathname + location.search)); return; }
    if (user.role !== 'superadmin' && SUPER_ONLY.has(page)) { location.replace('/admin/index.html'); return; }
    layout(user);
    await refreshIfNeeded();
    setInterval(refreshIfNeeded, 5 * 60 * 1000);
  }

  await initI18n();
  applyTranslations();
  try {
    const mod = await import(`/assets/js/admin/${MODULES[page]}.js`);
    await mod.default({ user });
  } catch (err) {
    console.error(err);
    showToast(errorMessage(err), 'error');
  }
  applyTranslations();
}

await main();
