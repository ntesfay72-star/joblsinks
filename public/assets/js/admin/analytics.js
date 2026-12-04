import { api, downloadFile } from '/assets/js/api.js';
import { $, showToast, errorMessage } from '/assets/js/utils.js';
import { t, formatAmount } from '/assets/js/i18n.js';
import { lineChart, barChart } from '/assets/js/charts.js';
import { escapeHtml } from '/assets/js/admin-ui.js';

export default async function init() {
  let days = 30;
  let data = null;

  const render = () => {
    if (!data) return;
    const short = (labels) => labels.map((d) => d.slice(5));
    lineChart($('#c-reg'), { labels: short(data.registrations.labels), values: data.registrations.values, label: t('analytics.registrations') });
    lineChart($('#c-app'), { labels: short(data.applications.labels), values: data.applications.values, label: t('analytics.applications') });
    if (data.top_skills.length) barChart($('#c-skills'), { labels: data.top_skills.map((s) => s.skill), values: data.top_skills.map((s) => s.count), label: t('analytics.jobs') });
    else $('#c-skills').innerHTML = `<p class="muted">${escapeHtml(t('admin.noData'))}</p>`;
    $('#revenue').innerHTML = data.revenue.length
      ? data.revenue.map((r) => `<div class="card"><span class="value">${escapeHtml(formatAmount(r.total, r.currency))}</span><span class="muted">${escapeHtml(t('analytics.revenue'))} · ${r.count}</span></div>`).join('')
      : `<div class="card"><span class="value">—</span><span class="muted">${escapeHtml(t('analytics.revenue'))}</span></div>`;
    const top = Math.max(1, data.funnel[0]?.count || 1);
    $('#funnel').innerHTML = data.funnel.map((f) => `<div class="funnel-row"><span>${escapeHtml(t('analytics.step.' + f.step))}</span>
      <div class="bar" role="img" aria-label="${f.count}"><span style="width:${Math.round((f.count / top) * 100)}%"></span></div><strong>${f.count}</strong></div>`).join('');
  };

  async function load() {
    try { data = await api.get('/admin/analytics?days=' + days, { fresh: true }); render(); }
    catch (e) { showToast(errorMessage(e), 'error'); }
  }
  $('#range').addEventListener('change', (e) => { days = Number(e.target.value); load(); });
  $('#export').addEventListener('click', async (e) => {
    e.currentTarget.disabled = true;
    try { await downloadFile('/admin/analytics/export?days=' + days, 'analytics.csv'); } catch (ex) { showToast(errorMessage(ex), 'error'); }
    e.currentTarget.disabled = false;
  });
  document.addEventListener('languagechange', render);
  document.addEventListener('themechange', render);
  await load();
}
