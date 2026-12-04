import { api } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { pager, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const body = $('#rows');
  const state = { page: 1, status: 'open' };
  let rows = [];
  const render = () => {
    body.innerHTML = rows.length ? rows.map((r) => `<tr data-id="${r.id}">
      <td><a href="/job-details.html?id=${r.job_id}" target="_blank" rel="noopener" dir="auto">${escapeHtml(r.job_title)}</a></td>
      <td><span class="badge">${escapeHtml(t('report.reasons.' + r.reason))}</span><div class="small muted" dir="auto">${escapeHtml(r.details || '')}</div></td>
      <td>${escapeHtml(r.reporter)}</td><td class="small">${escapeHtml(formatDateTime(r.created_at))}</td>
      <td class="row-btns">${r.status === 'open' ? `
        <button class="btn btn-danger btn-sm" type="button" data-act="resolve-reject">${escapeHtml(t('admin.rejectJob'))}</button>
        <button class="btn btn-accent btn-sm" type="button" data-act="resolved">${escapeHtml(t('admin.resolve'))}</button>
        <button class="btn btn-ghost btn-sm" type="button" data-act="dismissed">${escapeHtml(t('admin.dismiss'))}</button>` : `<span class="badge">${escapeHtml(t('report.status.' + r.status))}</span>`}</td></tr>`).join('') : emptyRow(5);
  };
  async function load() {
    body.innerHTML = tableSkeleton(5);
    try {
      const res = await api.get(`/admin/reports?status=${state.status}&page=${state.page}&limit=20`);
      rows = res.data; render();
      pager($('#pager'), { page: res.page, total: res.total, limit: res.limit }, (n) => { state.page = n; load(); });
    } catch (e) { showToast(errorMessage(e), 'error'); }
  }
  $('#status').addEventListener('change', (e) => { state.status = e.target.value; state.page = 1; load(); });
  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const r = rows.find((x) => String(x.id) === b.closest('tr').dataset.id);
    const act = b.dataset.act;
    try {
      await api.patch(`/admin/reports/${r.id}`, { status: act === 'dismissed' ? 'dismissed' : 'resolved', reject_job: act === 'resolve-reject' });
      showToast(t('admin.saved'), 'success'); load();
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  });
  document.addEventListener('languagechange', render);
  await load();
}
