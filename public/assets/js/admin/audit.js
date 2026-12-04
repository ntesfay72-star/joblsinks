import { api } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime, debounce } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { pager, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const list = $('#timeline');
  const state = { page: 1, action: '' };
  const label = (a) => { const k = 'audit.' + a; const v = t(k); return v === k ? a : v; };
  async function load() {
    list.innerHTML = '<li class="tl-item"><div class="skeleton sk-line"></div></li>'.repeat(5);
    try {
      const res = await api.get(`/admin/audit-logs?page=${state.page}&limit=25&action=${encodeURIComponent(state.action)}`);
      list.innerHTML = res.data.length ? res.data.map((l) => {
        const meta = l.meta && Object.keys(l.meta).length ? Object.entries(l.meta).map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · ') : '';
        return `<li class="tl-item"><span class="tl-dot" aria-hidden="true"></span><div>
          <strong>${escapeHtml(label(l.action))}</strong>
          ${l.target_type ? `<span class="badge">${escapeHtml(l.target_type)}${l.target_id ? ' #' + l.target_id : ''}</span>` : ''}
          <div class="muted small">${escapeHtml(l.admin_name || '—')} · ${escapeHtml(formatDateTime(l.created_at))} · ${escapeHtml(l.ip || '')}</div>
          ${meta ? `<div class="small meta" dir="auto">${escapeHtml(meta)}</div>` : ''}</div></li>`;
      }).join('') : `<li class="muted center">${escapeHtml(t('admin.noData'))}</li>`;
      pager($('#pager'), { page: res.page, total: res.total, limit: res.limit }, (n) => { state.page = n; load(); });
    } catch (e) { showToast(errorMessage(e), 'error'); }
  }
  $('#action').addEventListener('input', debounce((e) => { state.action = e.target.value.trim(); state.page = 1; load(); }, 400));
  document.addEventListener('languagechange', load);
  await load();
}
