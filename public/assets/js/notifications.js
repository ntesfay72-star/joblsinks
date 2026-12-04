// Notification bell: unread badge + dropdown, polled every 60 s (paused while the tab is hidden).
import { api, getUser } from '/assets/js/api.js';
import { t, applyTranslations } from '/assets/js/i18n.js';
import { escapeHtml, timeAgo } from '/assets/js/utils.js';

const POLL_MS = 60_000;
const SEEN_KEY = 'js_notif_seen';

function link(n, role) {
  const d = n.data || {};
  switch (n.type) {
    case 'application_new': return `/employer/applicants.html?job=${d.job_id}`;
    case 'application_status': return '/applications.html';
    case 'job_approved':
    case 'job_rejected': return '/employer/my-jobs.html';
    case 'job_pending': return '/admin/jobs.html?status=pending';
    default: return role === 'employer' ? '/employer/my-jobs.html' : '/dashboard.html';
  }
}

function message(n) {
  const d = { ...(n.data || {}) };
  if (d.status) d.status = t('status.' + d.status);
  const key = `notify.${n.type}`;
  const txt = t(key, d);
  return txt === key ? t('notify.generic') : txt;
}

export function initNotifications(host) {
  const user = getUser();
  if (!host || !user) return;

  host.className = 'bell';
  host.innerHTML = `
    <button class="icon-btn bell-btn" type="button" aria-haspopup="true" aria-expanded="false" data-i18n-aria-label="notify.title">
      🔔<span class="bell-badge hidden" aria-hidden="true">0</span>
    </button>
    <div class="bell-panel hidden" role="region" data-i18n-aria-label="notify.title">
      <div class="bell-head"><strong data-i18n="notify.title"></strong>
        <button class="btn btn-ghost btn-sm" type="button" data-act="read-all" data-i18n="notify.markAll"></button></div>
      <ul class="bell-list" aria-live="polite"></ul>
    </div>
    <span class="sr-only" aria-live="polite" id="bell-live"></span>`;
  applyTranslations(host);

  const btn = host.querySelector('.bell-btn');
  const badge = host.querySelector('.bell-badge');
  const panel = host.querySelector('.bell-panel');
  const list = host.querySelector('.bell-list');
  const live = host.querySelector('#bell-live');
  let items = [];
  let unread = 0;
  let timer = null;
  let stopped = false;

  const render = () => {
    badge.textContent = unread > 99 ? '99+' : String(unread);
    badge.classList.toggle('hidden', unread === 0);
    btn.setAttribute('aria-label', `${t('notify.title')}${unread ? ` (${unread})` : ''}`);
    list.innerHTML = items.length
      ? items.map((n) => `<li><a class="bell-item ${n.read_at ? '' : 'unread'}" href="${link(n, user.role)}" data-id="${n.id}">
            <span>${escapeHtml(message(n))}</span><small class="muted">${escapeHtml(timeAgo(n.created_at))}</small></a></li>`).join('')
      : `<li class="bell-empty muted">${escapeHtml(t('notify.empty'))}</li>`;
  };

  async function poll() {
    if (stopped || document.hidden) return;
    try {
      const res = await api.get('/notifications?limit=10', { noRedirect: true });
      items = res.data;
      const before = unread;
      unread = res.unread;
      render();
      if (unread > before && before !== 0 || (unread > 0 && !sessionStorage.getItem(SEEN_KEY))) {
        live.textContent = t('notify.newCount', { n: unread });
        sessionStorage.setItem(SEEN_KEY, '1');
      }
    } catch (e) {
      if (e.status === 401) { stopped = true; clearInterval(timer); } // session ended; stop polling quietly
    }
  }

  const setOpen = (open) => {
    panel.classList.toggle('hidden', !open);
    btn.setAttribute('aria-expanded', String(open));
    if (open) poll();
  };

  btn.addEventListener('click', (e) => { e.stopPropagation(); setOpen(panel.classList.contains('hidden')); });
  document.addEventListener('click', (e) => { if (!host.contains(e.target)) setOpen(false); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.classList.contains('hidden')) { setOpen(false); btn.focus(); } });

  panel.addEventListener('click', async (e) => {
    if (e.target.closest('[data-act="read-all"]')) {
      items = items.map((n) => ({ ...n, read_at: n.read_at || 'now' }));
      unread = 0; render();
      api.post('/notifications/read-all', {}, { noRedirect: true, keepCache: true }).catch(() => poll());
      return;
    }
    const a = e.target.closest('.bell-item');
    if (a && a.classList.contains('unread')) {
      api.patch(`/notifications/${a.dataset.id}/read`, {}, { noRedirect: true, keepCache: true }).catch(() => {});
    }
  });

  document.addEventListener('languagechange', render);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
  poll();
  timer = setInterval(poll, POLL_MS);
}
