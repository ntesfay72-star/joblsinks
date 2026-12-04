import { api } from '/assets/js/api.js';
import { $, showToast, errorMessage, openModal, formatDateTime } from '/assets/js/utils.js';
import { t, formatAmount } from '/assets/js/i18n.js';
import { confirmDialog, tableSkeleton, emptyRow, escapeHtml } from '/assets/js/admin-ui.js';
import { lineChart } from '/assets/js/charts.js';

const fmtRate = (n) => Number(n).toLocaleString('en-US', { maximumFractionDigits: 6 });

export default async function init() {
  const body = $('#rows');
  let rows = [];

  const render = () => {
    body.innerHTML = rows.length ? rows.map((c) => {
      const u = c.usage;
      const used = u.jobs + u.donations + u.users;
      return `<tr data-code="${c.code}">
        <td><strong>${c.code}</strong>${Number(c.is_default) ? ` <span class="badge badge-active">${escapeHtml(t('currency.default'))}</span>` : ''}</td>
        <td>${escapeHtml(c.name)}</td><td>${escapeHtml(c.symbol)}</td>
        <td>${c.code === 'USD' ? '1' : fmtRate(c.exchange_rate_to_usd)} <span class="muted small">/ 1 USD</span></td>
        <td>${Number(c.is_active) ? `<span class="badge badge-active">${escapeHtml(t('status.active'))}</span>` : `<span class="badge badge-closed">${escapeHtml(t('currency.inactive'))}</span>`}</td>
        <td class="small">${used ? escapeHtml(t('currency.usage', { jobs: u.jobs, donations: u.donations, users: u.users })) : '—'}</td>
        <td class="row-btns">
          <button class="btn btn-ghost btn-sm" type="button" data-act="edit">${escapeHtml(t('common.edit'))}</button>
          <button class="btn btn-ghost btn-sm" type="button" data-act="history">${escapeHtml(t('currency.history'))}</button>
          ${!Number(c.is_default) && Number(c.is_active) ? `<button class="btn btn-ghost btn-sm" type="button" data-act="default">${escapeHtml(t('currency.setDefault'))}</button>` : ''}
          ${!Number(c.is_default) ? `<button class="btn btn-ghost btn-sm" type="button" data-act="toggle">${escapeHtml(t(Number(c.is_active) ? 'currency.deactivate' : 'currency.activate'))}</button>` : ''}
          ${!Number(c.is_default) && c.code !== 'USD' ? `<button class="btn btn-danger btn-sm" type="button" data-act="delete" ${used ? `title="${escapeHtml(t('currency.inUseHint'))}"` : ''}>${escapeHtml(t('common.delete'))}</button>` : ''}
        </td></tr>`;
    }).join('') : emptyRow(7);
  };

  async function load() {
    body.innerHTML = tableSkeleton(7);
    try { rows = (await api.get('/admin/currencies', { fresh: true })).data; render(); }
    catch (e) { showToast(errorMessage(e), 'error'); }
  }

  function form(c) {
    const isNew = !c;
    const m = openModal(`<h2>${escapeHtml(t(isNew ? 'currency.add' : 'common.edit'))}${isNew ? '' : ' · ' + c.code}</h2>
      <form id="cf" novalidate>
        <div class="form-group"><label for="cf-code">${escapeHtml(t('currency.code'))}</label><input id="cf-code" name="code" maxlength="3" ${isNew ? '' : 'disabled'} value="${isNew ? '' : c.code}" style="text-transform:uppercase" required></div>
        <div class="form-group"><label for="cf-name">${escapeHtml(t('currency.name'))}</label><input id="cf-name" name="name" maxlength="80" value="${isNew ? '' : escapeHtml(c.name)}" required></div>
        <div class="form-row"><div class="form-group"><label for="cf-sym">${escapeHtml(t('currency.symbol'))}</label><input id="cf-sym" name="symbol" maxlength="8" value="${isNew ? '' : escapeHtml(c.symbol)}" required></div>
          <div class="form-group"><label for="cf-dec">${escapeHtml(t('currency.decimals'))}</label><input id="cf-dec" name="decimal_places" type="number" min="0" max="4" value="${isNew ? 2 : c.decimal_places}"></div></div>
        <div class="form-group"><label for="cf-rate">${escapeHtml(t('currency.rate'))} (1 USD = ?)</label><input id="cf-rate" name="exchange_rate_to_usd" type="number" step="any" min="0" value="${isNew ? '' : c.exchange_rate_to_usd}" ${!isNew && c.code === 'USD' ? 'disabled' : ''} required></div>
        <p id="cf-err" class="field-error" role="alert"></p>
        <button class="btn btn-block" type="submit">${escapeHtml(t('common.save'))}</button></form>`);
    $('#cf', m.el).addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const f = ev.target;
      const body = { name: f.name.value.trim(), symbol: f.symbol.value.trim(), decimal_places: f.decimal_places.value };
      if (!f.exchange_rate_to_usd.disabled) body.exchange_rate_to_usd = f.exchange_rate_to_usd.value;
      try {
        if (isNew) await api.post('/admin/currencies', { ...body, code: f.code.value.trim().toUpperCase() });
        else await api.put(`/admin/currencies/${c.code}`, body);
        m.close(); showToast(t('admin.saved'), 'success'); load();
      } catch (ex) { $('#cf-err', m.el).textContent = errorMessage(ex); }
    });
  }

  async function history(c) {
    try {
      const res = await api.get(`/admin/currencies/${c.code}/history`, { fresh: true });
      const list = res.data.slice().reverse();
      const m = openModal(`<h2>${escapeHtml(t('currency.history'))} · ${c.code}</h2>
        ${list.length > 1 ? '<div id="hchart" class="chart"></div>' : ''}
        <div class="table-wrap"><table class="data"><thead><tr><th>${escapeHtml(t('admin.col.date'))}</th><th>${escapeHtml(t('currency.rate'))}</th><th>${escapeHtml(t('currency.source'))}</th></tr></thead><tbody>
        ${res.data.map((h) => `<tr><td class="small">${escapeHtml(formatDateTime(h.created_at))}</td><td>${fmtRate(h.rate)}</td><td>${escapeHtml(h.source)}</td></tr>`).join('') || emptyRow(3)}</tbody></table></div>`);
      if (list.length > 1) lineChart($('#hchart', m.el), { labels: list.map((h) => h.created_at.slice(5, 16)), values: list.map((h) => Number(h.rate)), label: c.code });
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  }

  async function refresh() {
    const btn = $('#refresh');
    btn.disabled = true;
    try {
      const prev = await api.post('/admin/currencies/refresh', { apply: false });
      if (!prev.changes.length) { showToast(prev.message, 'info'); return; }
      const table = `<div class="table-wrap"><table class="data"><thead><tr><th>${escapeHtml(t('currency.code'))}</th><th>${escapeHtml(t('currency.before'))}</th><th>${escapeHtml(t('currency.after'))}</th><th>Δ</th></tr></thead><tbody>
        ${prev.changes.map((d) => { const pct = d.old ? ((d.new - d.old) / d.old) * 100 : 0; return `<tr><td><strong>${d.code}</strong></td><td>${fmtRate(d.old)}</td><td>${fmtRate(d.new)}</td><td class="${pct >= 0 ? 'diff-up' : 'diff-down'}">${pct >= 0 ? '+' : ''}${pct.toFixed(2)}%</td></tr>`; }).join('')}</tbody></table></div>`;
      const ok = await new Promise((resolve) => {
        let answered = false;
        const m = openModal(`<h2>${escapeHtml(t('currency.refreshApi'))}</h2><p class="muted">${escapeHtml(t('currency.refreshConfirm'))}</p>${table}
          <div class="modal-actions"><button class="btn btn-ghost" type="button" data-x="no">${escapeHtml(t('common.cancel'))}</button><button class="btn" type="button" data-x="yes">${escapeHtml(t('currency.applyChanges'))}</button></div>`,
        { onClose: () => { if (!answered) resolve(false); } });
        m.el.querySelector('[data-x="no"]').addEventListener('click', m.close);
        m.el.querySelector('[data-x="yes"]').addEventListener('click', () => { answered = true; resolve(true); m.close(); });
      });
      if (!ok) return;
      await api.post('/admin/currencies/refresh', { apply: true });
      showToast(t('admin.saved'), 'success'); load();
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
    finally { btn.disabled = false; }
  }

  $('#add').addEventListener('click', () => form(null));
  $('#refresh').addEventListener('click', refresh);
  body.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act]');
    if (!b) return;
    const c = rows.find((r) => r.code === b.closest('tr').dataset.code);
    try {
      switch (b.dataset.act) {
        case 'edit': form(c); break;
        case 'history': await history(c); break;
        case 'default':
          if (!(await confirmDialog(t('currency.defaultConfirm', { code: c.code }), { danger: false }))) return;
          await api.patch(`/admin/currencies/${c.code}/default`, {}); showToast(t('admin.saved'), 'success'); load(); break;
        case 'toggle': await api.patch(`/admin/currencies/${c.code}/toggle`, {}); load(); break;
        case 'delete':
          if (!(await confirmDialog(t('currency.deleteConfirm', { code: c.code })))) return;
          await api.del(`/admin/currencies/${c.code}`); showToast(t('admin.deleted'), 'success'); load(); break;
        default: break;
      }
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  });
  document.addEventListener('languagechange', render);
  await load();
}
