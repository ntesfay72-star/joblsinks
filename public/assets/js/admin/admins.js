import { api, getUser } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { confirmDialog, roleBadge, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const me = getUser();
  const body = $('#rows');
  let rows = [];
  const render = () => {
    body.innerHTML = rows.length ? rows.map((a) => `<tr data-id="${a.id}">
      <td><strong>${escapeHtml(a.name)}</strong><div class="muted small">${escapeHtml(a.email)}</div></td><td>${roleBadge(a.role)}</td>
      <td>${Number(a.totp_enabled) ? '🔐' : '—'}</td><td class="small">${escapeHtml(formatDateTime(a.last_login))}</td>
      <td class="row-btns">${a.role === 'admin' ? `<button class="btn btn-danger btn-sm" type="button" data-act="revoke">${escapeHtml(t('admin.revoke'))}</button>` : '<span class="muted">—</span>'}</td></tr>`).join('') : emptyRow(5);
  };
  async function load() {
    body.innerHTML = tableSkeleton(5, 3);
    try { rows = (await api.get('/admin/admins')).data; render(); } catch (e) { showToast(errorMessage(e), 'error'); }
  }
  $('#admin-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target, err = $('#form-error');
    err.textContent = '';
    const pw = f.password.value;
    if (pw.length < 8 || !/[a-z]/.test(pw) || !/[A-Z]/.test(pw) || !/\d/.test(pw)) { err.textContent = t('admin.passwordPolicy'); return; }
    const btn = $('button[type=submit]', f);
    btn.disabled = true;
    try {
      await api.post('/admin/admins', { name: f.name.value.trim(), email: f.email.value.trim(), password: pw });
      f.reset(); showToast(t('admin.adminCreated'), 'success'); load();
    } catch (ex) { err.textContent = errorMessage(ex); }
    finally { btn.disabled = false; }
  });
  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act="revoke"]');
    if (!b) return;
    const a = rows.find((r) => String(r.id) === b.closest('tr').dataset.id);
    if (a.id === me.id || !(await confirmDialog(t('admin.confirmRevoke', { name: a.name })))) return;
    try { await api.patch(`/admin/users/${a.id}/role`, { role: 'seeker' }); showToast(t('admin.saved'), 'success'); load(); }
    catch (ex) { showToast(errorMessage(ex), 'error'); }
  });
  document.addEventListener('languagechange', render);
  await load();
}
