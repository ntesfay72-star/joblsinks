import { api, getUser } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  const me = getUser();
  const isSuper = me.role === 'superadmin';
  if (!isSuper) $('#test-form').closest('section').remove();
  let data = null;

  const card = (value, label, cls = '') => `<div class="card ${cls}"><span class="value">${escapeHtml(value)}</span><span class="muted">${escapeHtml(label)}</span></div>`;

  const render = () => {
    if (!data) return;
    const c = data.counts;
    const pct = Math.min(100, Math.round((data.sent_today / Math.max(1, data.gmail_limit)) * 100));
    $('#cards').innerHTML =
      card(c.pending, t('email.pending')) + card(c.processing, t('email.processing')) +
      card(c.failed, t('email.failed'), c.failed ? 'warn' : '') + card(c.sent, t('email.sent')) +
      `<div class="card"><span class="value">${data.sent_today} / ${data.gmail_limit}</span><span class="muted">${escapeHtml(t('email.dailyVsGmail'))}</span>
        <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}"><span style="width:${pct}%"></span></div>
        <small class="muted">${escapeHtml(t('email.siteLimit', { n: data.daily_limit }))} · ${escapeHtml(data.driver)}</small></div>`;
    $('#failed').innerHTML = data.failed.length ? data.failed.map((f) => `<tr data-id="${f.id}"><td>${escapeHtml(f.to_email)}</td><td><code class="small">${escapeHtml(f.template)}</code></td>
      <td class="small">${escapeHtml(f.last_error || '')}</td><td><button class="btn btn-ghost btn-sm" type="button" data-retry>${escapeHtml(t('email.retry'))}</button></td></tr>`).join('') : emptyRow(4);
    $('#sent').innerHTML = data.sent.length ? data.sent.map((s) => `<tr><td>${escapeHtml(s.to_email)}</td><td><code class="small">${escapeHtml(s.template)}</code></td><td class="small">${escapeHtml(formatDateTime(s.sent_at))}</td></tr>`).join('') : emptyRow(3);
  };

  async function load() {
    try { data = await api.get('/admin/email/health', { fresh: true }); render(); }
    catch (e) { showToast(errorMessage(e), 'error'); }
  }

  $('#failed').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-retry]');
    if (!b) return;
    b.disabled = true;
    try { await api.post(`/admin/email/retry/${b.closest('tr').dataset.id}`, {}); showToast(t('email.requeued'), 'success'); load(); }
    catch (ex) { showToast(errorMessage(ex), 'error'); b.disabled = false; }
  });

  $('#test-form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('button[type=submit]', e.target);
    const out = $('#test-result');
    btn.disabled = true; out.textContent = t('common.loading'); out.className = 'small muted';
    try {
      const res = await api.post('/admin/email/test', { to: $('#test-to').value.trim(), locale: $('#test-locale').value });
      out.textContent = `✅ ${res.message} (${res.duration_ms} ms)`; out.className = 'small diff-up';
    } catch (ex) { out.textContent = `❌ ${errorMessage(ex)}`; out.className = 'small diff-down'; }
    finally { btn.disabled = false; load(); }
  });

  document.addEventListener('languagechange', render);
  await load();
  setInterval(load, 30000);
}
