import { api } from '/assets/js/api.js';
import { $, showToast, errorMessage, openModal } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { confirmDialog, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const body = $('#rows');
  let rows = [];
  const render = () => {
    body.innerHTML = rows.length ? rows.map((c) => `<tr data-id="${c.id}"><td class="icon-cell">${escapeHtml(c.icon)}</td><td dir="auto">${escapeHtml(c.name)}</td>
      <td class="row-btns"><button class="btn btn-ghost btn-sm" type="button" data-act="edit">${escapeHtml(t('common.edit'))}</button>
      <button class="btn btn-danger btn-sm" type="button" data-act="delete">${escapeHtml(t('common.delete'))}</button></td></tr>`).join('') : emptyRow(3);
  };
  async function load() {
    body.innerHTML = tableSkeleton(3, 4);
    try { rows = (await api.get('/categories?_=' + Date.now())).data; render(); } // cache-bust the 5-min HTTP cache
    catch (e) { showToast(errorMessage(e), 'error'); }
  }
  function edit(c) {
    const m = openModal(`<h2>${escapeHtml(t(c ? 'admin.editCategory' : 'admin.addCategory'))}</h2>
      <form id="cf"><div class="form-group"><label for="cn">${escapeHtml(t('admin.name'))}</label><input id="cn" maxlength="100" required dir="auto" value="${escapeHtml(c?.name || '')}"></div>
      <div class="form-group"><label for="ci">${escapeHtml(t('admin.icon'))}</label><input id="ci" maxlength="20" value="${escapeHtml(c?.icon || '💼')}"></div>
      <button class="btn btn-block" type="submit">${escapeHtml(t('common.save'))}</button></form>`);
    $('#cf', m.el).addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = { name: $('#cn', m.el).value.trim(), icon: $('#ci', m.el).value.trim() };
      if (!body.name) return;
      try { c ? await api.put(`/admin/categories/${c.id}`, body) : await api.post('/admin/categories', body); m.close(); showToast(t('admin.saved'), 'success'); load(); }
      catch (ex) { showToast(errorMessage(ex), 'error'); }
    });
  }
  $('#add').addEventListener('click', () => edit(null));
  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const c = rows.find((r) => String(r.id) === b.closest('tr').dataset.id);
    if (b.dataset.act === 'edit') return edit(c);
    if (!(await confirmDialog(t('admin.confirmDeleteCategory', { name: c.name })))) return;
    try { await api.del(`/admin/categories/${c.id}`); showToast(t('admin.deleted'), 'success'); load(); }
    catch (ex) { showToast(errorMessage(ex), 'error'); }
  });
  document.addEventListener('languagechange', render);
  await load();
}
