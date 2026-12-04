import { api, getUser } from '/assets/js/api.js';
import { $, showToast, errorMessage, formatDateTime } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { emptyRow, escapeHtml } from '/assets/js/admin-ui.js';

const bytes = (n) => (n == null ? '—' : n > 1e9 ? `${(n / 1e9).toFixed(1)} GB` : `${(n / 1e6).toFixed(1)} MB`);

export default async function init() {
  if (getUser().role !== 'superadmin') $('#check')?.remove();
  let data = null;

  const render = () => {
    if (!data) return;
    const used = data.disk_total ? Math.round(((data.disk_total - data.disk_free) / data.disk_total) * 100) : null;
    const card = (v, l, cls = '') => `<div class="card ${cls}"><span class="value">${escapeHtml(v)}</span><span class="muted">${escapeHtml(l)}</span></div>`;
    $('#cards').innerHTML = card(data.php, 'PHP') + card(data.mysql, 'MySQL') +
      card(`${bytes(data.disk_free)}${used != null ? ` (${used}%)` : ''}`, t('system.diskFree'), used > 90 ? 'warn' : '') +
      card(bytes(data.db_size), t('system.dbSize')) + card(data.failed_emails, t('email.failed'), data.failed_emails ? 'warn' : '');
    const now = new Date(String(data.time)).getTime();
    $('#cron').innerHTML = data.cron.length ? data.cron.map((c) => {
      const age = (now - new Date(String(c.last_run).replace(' ', 'T')).getTime()) / 1000;
      const limit = data.cron_expected[c.name] || data.cron_expected[c.name.replace(/^digest_.*/, 'daily')] || 90000;
      const stale = age > limit;
      return `<tr><td><code>${escapeHtml(c.name)}</code></td><td class="small">${escapeHtml(formatDateTime(c.last_run))}</td>
        <td><span class="badge badge-${c.last_status === 'ok' && !stale ? 'active' : 'rejected'}">${escapeHtml(stale ? t('system.stale') : c.last_status)}</span></td><td class="small muted">${escapeHtml(c.message || '')}</td></tr>`;
    }).join('') : emptyRow(4, 'system.noCron');
    $('#errors').innerHTML = data.errors.length ? data.errors.map((e) => `<tr><td class="small">${escapeHtml(formatDateTime(e.created_at))}</td><td class="small" dir="ltr">${escapeHtml(String(e.message).slice(0, 300))}</td></tr>`).join('') : emptyRow(2);
  };

  async function load() {
    try { data = await api.get('/admin/system-health', { fresh: true }); render(); }
    catch (e) { showToast(errorMessage(e), 'error'); }
  }

  $('#check')?.addEventListener('click', async (e) => {
    const btn = e.currentTarget;
    btn.disabled = true;
    $('#check-result').innerHTML = `<p class="muted">${escapeHtml(t('common.loading'))}</p>`;
    try {
      const res = await api.post('/admin/system-health/check', {});
      $('#check-result').innerHTML = `<section class="panel"><ul class="checklist">${res.checks.map((c) =>
        `<li><span aria-hidden="true">${c.ok ? '✅' : '❌'}</span> <strong>${escapeHtml(t('system.check.' + c.name))}</strong> — ${escapeHtml(c.detail)} <span class="muted small">${c.ms} ms</span></li>`).join('')}</ul></section>`;
    } catch (ex) { showToast(errorMessage(ex), 'error'); $('#check-result').innerHTML = ''; }
    finally { btn.disabled = false; }
  });
  document.addEventListener('languagechange', render);
  await load();
}
