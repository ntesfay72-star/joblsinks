import { api, getUser, downloadFile } from '/assets/js/api.js';
import { $, $$, debounce, showToast, errorMessage, formatDateTime, startImpersonation, openModal } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { initTabs } from '/assets/js/tabs.js';
import { pager, confirmDialog, roleBadge, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const me = getUser();
  const isSuper = me.role === 'superadmin';
  if (!isSuper) $$('.super-only').forEach((el) => el.remove());
  const body = $('#rows');
  const ROLES = ['', 'seeker', 'employer', 'admin'];
  const state = { page: 1, q: '', role: '', verified: '', suspended: '', bounced: '' };
  const LIMIT = 20;
  let rows = [];
  const selected = new Set();

  const canManage = (u) => u.id !== me.id && u.role !== 'superadmin' && (u.role !== 'admin' || isSuper);
  const tabList = () => ROLES.map((r) => ({ id: r, label: t(r ? 'role.' + r : 'admin.allRoles') }));
  const tabs = initTabs($('#tabs'), { tabs: tabList(), active: '', ariaLabel: t('admin.nav.users'), onChange: (id) => { state.role = id; state.page = 1; load(); } });

  const query = () => new URLSearchParams(Object.fromEntries(Object.entries(state).filter(([k, v]) => v !== '' && k !== 'page')));

  const paintBulk = () => {
    $('#bulk').classList.toggle('hidden', selected.size === 0);
    $('#bulk-n').textContent = t('admin.selectedN', { n: selected.size });
    const all = $('#sel-all');
    const selectable = rows.filter(canManage);
    all.checked = selectable.length > 0 && selectable.every((r) => selected.has(r.id));
    all.indeterminate = !all.checked && selectable.some((r) => selected.has(r.id));
  };

  const render = () => {
    body.innerHTML = rows.length ? rows.map((u) => `<tr data-id="${u.id}">
      <td class="chk">${canManage(u) ? `<input type="checkbox" data-sel aria-label="${escapeHtml(u.name)}" ${selected.has(u.id) ? 'checked' : ''}>` : ''}</td>
      <td><strong>${escapeHtml(u.name)}</strong><div class="muted small">${escapeHtml(u.email)}</div>
        <div>${Number(u.email_verified) ? '' : `<span class="badge badge-unverified">${escapeHtml(t('admin.f.unverified'))}</span> `}${Number(u.email_bounced) ? `<span class="badge badge-bounced">${escapeHtml(t('admin.f.bounced'))}</span>` : ''}</div></td>
      <td>${isSuper && canManage(u) ? `<select data-act="role" aria-label="${escapeHtml(t('admin.changeRole'))}">${['seeker', 'employer', 'admin'].map((r) => `<option value="${r}" ${r === u.role ? 'selected' : ''}>${escapeHtml(t('role.' + r))}</option>`).join('')}</select>` : roleBadge(u.role)}</td>
      <td>${Number(u.suspended) ? `<span class="badge badge-rejected">${escapeHtml(t('admin.suspended'))}</span>` : `<span class="badge badge-active">${escapeHtml(t('status.active'))}</span>`}</td>
      <td class="small">${escapeHtml(formatDateTime(u.last_login))}</td>
      <td class="row-btns">${canManage(u) ? `
        <button class="btn btn-ghost btn-sm" type="button" data-act="suspend">${escapeHtml(t(Number(u.suspended) ? 'admin.unsuspend' : 'admin.suspend'))}</button>
        ${isSuper && !Number(u.suspended) ? `<button class="btn btn-ghost btn-sm" type="button" data-act="impersonate">${escapeHtml(t('admin.impersonate'))}</button>` : ''}
        <button class="btn btn-danger btn-sm" type="button" data-act="delete">${escapeHtml(t('common.delete'))}</button>` : '<span class="muted">—</span>'}</td></tr>`).join('') : emptyRow(6);
    paintBulk();
  };

  async function load() {
    body.innerHTML = tableSkeleton(6);
    try {
      const p = query(); p.set('page', state.page); p.set('limit', LIMIT);
      const res = await api.get('/admin/users?' + p, { fresh: true });
      rows = res.data; render();
      pager($('#pager'), { page: res.page, total: res.total, limit: res.limit }, (n) => { state.page = n; load(); });
    } catch (e) { showToast(errorMessage(e), 'error'); }
  }

  $('#q').addEventListener('input', debounce((e) => { state.q = e.target.value.trim(); state.page = 1; load(); }, 400));
  [['f-verified', 'verified'], ['f-suspended', 'suspended'], ['f-bounced', 'bounced']].forEach(([id, key]) =>
    $('#' + id).addEventListener('change', (e) => { state[key] = e.target.value; state.page = 1; load(); }));

  $('#export').addEventListener('click', async (e) => {
    e.currentTarget.disabled = true;
    try { await downloadFile('/admin/users/export?' + query(), 'users.csv'); } catch (ex) { showToast(errorMessage(ex), 'error'); }
    e.currentTarget.disabled = false;
  });

  /* selection */
  body.addEventListener('change', (e) => {
    if (!e.target.matches('[data-sel]')) return;
    const id = Number(e.target.closest('tr').dataset.id);
    e.target.checked ? selected.add(id) : selected.delete(id);
    paintBulk();
  });
  $('#sel-all').addEventListener('change', (e) => {
    rows.filter(canManage).forEach((r) => (e.target.checked ? selected.add(r.id) : selected.delete(r.id)));
    render();
  });

  function composeEmail() {
    const m = openModal(`<h2>${escapeHtml(t('admin.emailSelected'))}</h2>
      <form id="em"><p class="muted">${escapeHtml(t('admin.emailTo', { n: selected.size }))}</p>
        <div class="form-group"><label for="em-s">${escapeHtml(t('admin.emailSubject'))}</label><input id="em-s" maxlength="150" required dir="auto"></div>
        <div class="form-group"><label for="em-m">${escapeHtml(t('admin.emailMessage'))}</label><textarea id="em-m" rows="6" maxlength="5000" required dir="auto"></textarea></div>
        <button class="btn btn-block" type="submit">${escapeHtml(t('admin.send'))}</button></form>`);
    $('#em', m.el).addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const payload = { ids: [...selected], subject: $('#em-s', m.el).value.trim(), message: $('#em-m', m.el).value.trim() };
      if (!payload.subject || !payload.message) return;
      try {
        let res;
        try { res = await api.post('/admin/users/email', payload); }
        catch (ex) {
          if (ex.status !== 409) throw ex;
          if (!(await confirmDialog(ex.message, { danger: false, okLabel: t('admin.send') }))) return;
          res = await api.post('/admin/users/email', { ...payload, confirm: true });
        }
        m.close(); showToast(res.message || t('admin.saved'), 'success');
      } catch (ex) { showToast(errorMessage(ex), 'error'); }
    });
  }

  $('#bulk').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-bulk]');
    if (!b) return;
    const action = b.dataset.bulk;
    if (action === 'email') { composeEmail(); return; }
    const danger = action === 'delete';
    if (!(await confirmDialog(t('admin.bulkConfirm.' + action, { n: selected.size }), { danger }))) return;
    try {
      const res = await api.post('/admin/users/bulk', { action, ids: [...selected] });
      showToast(res.message, 'success');
      selected.clear(); load();
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  });

  body.addEventListener('change', async (e) => {
    if (!e.target.matches('select[data-act="role"]')) return;
    const u = rows.find((r) => String(r.id) === e.target.closest('tr').dataset.id);
    try { await api.patch(`/admin/users/${u.id}/role`, { role: e.target.value }); showToast(t('admin.saved'), 'success'); load(); }
    catch (ex) { showToast(errorMessage(ex), 'error'); load(); }
  });

  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act]');
    if (!b || b.tagName === 'SELECT') return;
    const u = rows.find((r) => String(r.id) === b.closest('tr').dataset.id);
    try {
      if (b.dataset.act === 'suspend') {
        await api.patch(`/admin/users/${u.id}/suspend`, { suspended: !Number(u.suspended) });
        showToast(t('admin.saved'), 'success'); load();
      } else if (b.dataset.act === 'delete') {
        if (!(await confirmDialog(t('admin.confirmDeleteUser', { name: u.name })))) return;
        await api.del(`/admin/users/${u.id}`);
        showToast(t('admin.deleted'), 'success'); load();
      } else if (b.dataset.act === 'impersonate') {
        if (!(await confirmDialog(t('admin.confirmImpersonate', { name: u.name }), { danger: false }))) return;
        const res = await api.post(`/admin/impersonate/${u.id}`, {});
        startImpersonation(res.token, res.user);
        location.href = res.user.role === 'employer' ? '/employer/my-jobs.html' : '/dashboard.html';
      }
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  });
  document.addEventListener('languagechange', () => { tabs.setTabs(tabList()); render(); });
  await load();
}
