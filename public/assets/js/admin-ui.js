// Shared helpers for the admin page modules (kept separate from admin.js, which is the entry point).
import { openModal, escapeHtml, formatDateTime, t } from '/assets/js/utils.js';

export { escapeHtml, formatDateTime, t };

export function pager(el, { page, total, limit }, go) {
  const pages = Math.max(1, Math.ceil(total / limit));
  if (pages <= 1) { el.innerHTML = ''; return; }
  el.innerHTML = `<button class="btn btn-ghost btn-sm" type="button" data-p="${page - 1}" ${page <= 1 ? 'disabled' : ''}>${escapeHtml(t('common.prev'))}</button>
    <span class="muted">${escapeHtml(t('admin.pageOf', { page, pages }))} · ${escapeHtml(t('admin.totalRows', { n: total }))}</span>
    <button class="btn btn-ghost btn-sm" type="button" data-p="${page + 1}" ${page >= pages ? 'disabled' : ''}>${escapeHtml(t('common.next'))}</button>`;
  el.onclick = (e) => { const b = e.target.closest('[data-p]'); if (b && !b.disabled) go(Number(b.dataset.p)); };
}

/** Promise<boolean> confirmation dialog. */
export function confirmDialog(message, { danger = true, okLabel } = {}) {
  return new Promise((resolve) => {
    const m = openModal(`<h2>${escapeHtml(t('admin.confirm'))}</h2><p>${escapeHtml(message)}</p>
      <div class="modal-actions">
        <button class="btn btn-ghost" type="button" data-x="no">${escapeHtml(t('common.cancel'))}</button>
        <button class="btn ${danger ? 'btn-danger' : ''}" type="button" data-x="yes">${escapeHtml(okLabel || t('admin.confirm'))}</button></div>`,
    { onClose: () => resolve(false) });
    m.el.querySelector('[data-x="no"]').addEventListener('click', m.close);
    m.el.querySelector('[data-x="yes"]').addEventListener('click', () => { resolve(true); m.close(); });
  });
}

export const roleBadge = (r) => `<span class="badge role-${r}">${escapeHtml(t('role.' + r))}</span>`;
export const statusBadge = (s) => `<span class="badge badge-${s}">${escapeHtml(t('status.' + s))}</span>`;

export function tableSkeleton(cols, rows = 6) {
  const row = `<tr aria-hidden="true">${Array.from({ length: cols }, () => '<td><div class="skeleton sk-line"></div></td>').join('')}</tr>`;
  return Array.from({ length: rows }, () => row).join('');
}

export const emptyRow = (cols, key = 'admin.noData') => `<tr><td colspan="${cols}" class="muted center">${escapeHtml(t(key))}</td></tr>`;

/** Format a USD amount (donations are always stored/charged in USD). */
export const usd = (n) => new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(n);
