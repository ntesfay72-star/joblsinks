import { api } from '/assets/js/api.js';
import { $, debounce, showToast, errorMessage, formatDate, openModal } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { initTabs } from '/assets/js/tabs.js';
import { pager, confirmDialog, statusBadge, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

const REASONS = ['spam', 'wrong_category', 'incomplete', 'duplicate', 'other'];

/** Rejection dialog shared by single and bulk reject. Resolves {reason_code, note} or null. */
function askReason(titleKey = 'admin.reject') {
  return new Promise((resolve) => {
    let done = false;
    const m = openModal(`<h2>${escapeHtml(t(titleKey))}</h2><form id="rj">
      <div class="form-group"><label for="rc">${escapeHtml(t('admin.rejectReasonLabel'))}</label>
        <select id="rc">${REASONS.map((r) => `<option value="${r}">${escapeHtml(t('admin.reasons.' + r))}</option>`).join('')}</select></div>
      <div class="form-group"><label for="rs">${escapeHtml(t('admin.rejectNote'))}</label><textarea id="rs" maxlength="500" dir="auto"></textarea>
        <div class="hint" id="rs-hint">${escapeHtml(t('admin.rejectNoteHint'))}</div></div>
      <button class="btn btn-danger btn-block" type="submit">${escapeHtml(t('admin.reject'))}</button></form>`, { onClose: () => { if (!done) resolve(null); } });
    const sel = $('#rc', m.el), note = $('#rs', m.el);
    const sync = () => { note.required = sel.value === 'other'; };
    sel.addEventListener('change', sync); sync();
    $('#rj', m.el).addEventListener('submit', (ev) => {
      ev.preventDefault();
      if (sel.value === 'other' && !note.value.trim()) { note.focus(); return; }
      done = true;
      resolve({ reason_code: sel.value, note: note.value.trim() });
      m.close();
    });
  });
}

export default async function init() {
  const body = $('#rows');
  const TABS = ['reported', 'pending', 'approved', 'rejected', 'closed', 'draft'];
  const initial = new URLSearchParams(location.search).get('status');
  const state = { page: 1, q: '', status: TABS.includes(initial) ? initial : 'pending' };
  let rows = [];
  const selected = new Set();

  const tabList = () => TABS.map((s) => ({ id: s, label: t('admin.jobTabs.' + s) }));
  const tabs = initTabs($('#tabs'), {
    tabs: tabList(), active: state.status, ariaLabel: t('admin.nav.jobs'),
    onChange: (id) => { state.status = id; state.page = 1; selected.clear(); history.replaceState(null, '', `?status=${id}`); load(); },
  });

  const paintBulk = () => {
    $('#bulk').classList.toggle('hidden', selected.size === 0);
    $('#bulk-n').textContent = t('admin.selectedN', { n: selected.size });
    const all = $('#sel-all');
    all.checked = rows.length > 0 && rows.every((r) => selected.has(r.id));
    all.indeterminate = !all.checked && rows.some((r) => selected.has(r.id));
  };

  const render = () => {
    body.innerHTML = rows.length ? rows.map((j) => `<tr data-id="${j.id}">
      <td class="chk"><input type="checkbox" data-sel aria-label="${escapeHtml(j.title)}" ${selected.has(j.id) ? 'checked' : ''}></td>
      <td><a href="/job-details.html?id=${j.id}" target="_blank" rel="noopener" dir="auto">${escapeHtml(j.title)}</a>
        ${Number(j.open_reports) ? ` <span class="badge badge-rejected">🚩 ${j.open_reports}</span>` : ''}
        <div class="muted small">${escapeHtml(j.category)} · ${escapeHtml(j.location)} · ${escapeHtml(j.currency || '')}</div>
        ${j.rejection_reason && j.status === 'rejected' ? `<div class="small muted" dir="auto">${escapeHtml(j.rejection_reason)}</div>` : ''}</td>
      <td>${escapeHtml(j.company)}</td><td>${statusBadge(j.status)}</td><td>${j.views}</td><td class="small">${escapeHtml(formatDate(j.created_at))}</td>
      <td class="row-btns">
        ${j.status !== 'active' ? `<button class="btn btn-accent btn-sm" type="button" data-act="approve">${escapeHtml(t('admin.approve'))}</button>` : ''}
        ${j.status !== 'rejected' ? `<button class="btn btn-ghost btn-sm" type="button" data-act="reject">${escapeHtml(t('admin.reject'))}</button>` : ''}
        <button class="btn btn-danger btn-sm" type="button" data-act="delete">${escapeHtml(t('common.delete'))}</button></td></tr>`).join('') : emptyRow(7);
    paintBulk();
  };
  async function load() {
    body.innerHTML = tableSkeleton(7);
    try {
      const p = new URLSearchParams({ page: state.page, limit: 20, status: state.status, q: state.q });
      const res = await api.get('/admin/jobs?' + p, { fresh: true });
      rows = res.data; render();
      pager($('#pager'), { page: res.page, total: res.total, limit: res.limit }, (n) => { state.page = n; load(); });
    } catch (e) { showToast(errorMessage(e), 'error'); }
  }
  $('#q').addEventListener('input', debounce((e) => { state.q = e.target.value.trim(); state.page = 1; load(); }, 400));

  body.addEventListener('change', (e) => {
    if (!e.target.matches('[data-sel]')) return;
    const id = Number(e.target.closest('tr').dataset.id);
    e.target.checked ? selected.add(id) : selected.delete(id);
    paintBulk();
  });
  $('#sel-all').addEventListener('change', (e) => { rows.forEach((r) => (e.target.checked ? selected.add(r.id) : selected.delete(r.id))); render(); });

  $('#bulk').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-bulk]');
    if (!b) return;
    const action = b.dataset.bulk;
    try {
      let payload = { action, ids: [...selected] };
      if (action === 'reject') { const r = await askReason(); if (!r) return; payload = { ...payload, ...r }; }
      else if (!(await confirmDialog(t('admin.bulkConfirm.approveJobs', { n: selected.size }), { danger: false }))) return;
      const res = await api.post('/admin/jobs/bulk', payload);
      showToast(res.message, 'success'); selected.clear(); load();
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  });

  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const j = rows.find((r) => String(r.id) === b.closest('tr').dataset.id);
    try {
      if (b.dataset.act === 'approve') { await api.patch(`/admin/jobs/${j.id}/approve`, {}); showToast(t('admin.approved'), 'success'); load(); }
      else if (b.dataset.act === 'delete') {
        if (!(await confirmDialog(t('admin.confirmDeleteJob', { title: j.title })))) return;
        await api.del(`/admin/jobs/${j.id}`); showToast(t('admin.deleted'), 'success'); load();
      } else if (b.dataset.act === 'reject') {
        const r = await askReason();
        if (!r) return;
        await api.patch(`/admin/jobs/${j.id}/reject`, r);
        showToast(t('admin.rejected'), 'success'); load();
      }
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  });
  document.addEventListener('languagechange', () => { tabs.setTabs(tabList()); render(); });
  await load();
}
