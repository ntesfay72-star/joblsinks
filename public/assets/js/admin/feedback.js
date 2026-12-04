import { api } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime } from '/assets/js/utils.js';
import { pager, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const body = $('#rows');
  const state = { page: 1 };
  async function load() {
    body.innerHTML = tableSkeleton(4);
    try {
      const res = await api.get(`/admin/feedback?page=${state.page}&limit=20`);
      body.innerHTML = res.data.length ? res.data.map((f) => `<tr>
        <td class="small">${escapeHtml(formatDateTime(f.created_at))}</td><td>${f.rating ? '★'.repeat(f.rating) + '☆'.repeat(5 - f.rating) : '—'}</td>
        <td dir="auto">${escapeHtml(f.message)}</td><td class="small">${escapeHtml(f.user_name || f.email || '—')}</td></tr>`).join('') : emptyRow(4);
      pager($('#pager'), { page: res.page, total: res.total, limit: res.limit }, (n) => { state.page = n; load(); });
    } catch (e) { showToast(errorMessage(e), 'error'); }
  }
  await load();
}
