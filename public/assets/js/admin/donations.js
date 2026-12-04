import { api, getUser } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime } from '/assets/js/utils.js';
import { t, formatAmount } from '/assets/js/i18n.js';
import { initTabs } from '/assets/js/tabs.js';
import { pager, confirmDialog, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const body = $('#rows');
  const isSuper = getUser().role === 'superadmin';
  const STATUS = ['', 'paid', 'pending', 'failed', 'refunded'];
  const state = { page: 1, status: '' };
  const BADGE = { paid: 'active', pending: 'pending', failed: 'rejected', refunded: 'refunded' };
  const tabList = () => STATUS.map((s) => ({ id: s, label: t(s ? 'donation.' + s : 'applications.tabAll') }));
  const tabs = initTabs($('#tabs'), { tabs: tabList(), active: '', ariaLabel: t('admin.nav.donations'), onChange: (id) => { state.status = id; state.page = 1; load(); } });
  let last = null;

  const render = () => {
    if (!last) return;
    $('#sum').textContent = last.summary.length
      ? last.summary.map((s) => `${formatAmount(s.total, s.currency)} (${t('admin.paidCount', { n: s.count })})`).join(' · ')
      : t('admin.noData');
    body.innerHTML = last.data.length ? last.data.map((d) => `<tr data-id="${d.id}">
      <td class="small">${escapeHtml(formatDateTime(d.created_at))}</td><td><strong>${escapeHtml(formatAmount(d.major, d.currency))}</strong></td>
      <td><span class="badge badge-${BADGE[d.status] || 'pending'}">${escapeHtml(t('donation.' + d.status))}</span></td>
      <td>${escapeHtml(d.user_name || d.donor_email || '—')}</td><td><code class="small">${escapeHtml(d.stripe_session_id)}</code></td>
      <td>${isSuper && d.status === 'paid' ? `<button class="btn btn-ghost btn-sm" type="button" data-refund>${escapeHtml(t('admin.refund'))}</button>` : ''}</td></tr>`).join('') : emptyRow(6);
  };

  async function load() {
    body.innerHTML = tableSkeleton(6);
    try {
      last = await api.get(`/admin/donations?page=${state.page}&limit=20${state.status ? '&status=' + state.status : ''}`, { fresh: true });
      render();
      pager($('#pager'), { page: last.page, total: last.total, limit: last.limit }, (n) => { state.page = n; load(); });
    } catch (e) { showToast(errorMessage(e), 'error'); }
  }

  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-refund]');
    if (!b) return;
    const d = last.data.find((r) => String(r.id) === b.closest('tr').dataset.id);
    if (!(await confirmDialog(t('admin.refundConfirm', { amount: formatAmount(d.major, d.currency) })))) return;
    b.disabled = true;
    try { await api.post(`/admin/donations/${d.id}/refund`, {}); showToast(t('admin.refunded'), 'success'); load(); }
    catch (ex) { showToast(errorMessage(ex), 'error'); b.disabled = false; }
  });
  document.addEventListener('languagechange', () => { tabs.setTabs(tabList()); render(); });
  await load();
}
