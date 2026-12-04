import { api } from '/assets/js/api.js';
import { $, showToast, errorMessage, skeletonCards } from '/assets/js/utils.js';
import { t, formatAmount } from '/assets/js/i18n.js';
import { lineChart, barChart, pieChart, doughnutChart } from '/assets/js/charts.js';
import { escapeHtml, usd } from '/assets/js/admin-ui.js';

export default async function init() {
  const cards = $('#stat-cards');
  const range = $('#range');
  let data = null;

  const draw = () => {
    if (!data) return;
    const T = data.totals;
    cards.innerHTML = [
      ['👥', T.users, 'admin.stats.users'], ['💼', T.jobs, 'admin.stats.jobs'],
      ['📄', T.applications, 'admin.stats.applications'], ['☕', formatAmount(T.revenue, T.revenue_currency || 'USD'), 'admin.stats.revenue'],
      ['⏳', T.pending_jobs, 'admin.stats.pendingJobs', '/admin/jobs.html?status=pending'],
      ['🚩', T.open_reports, 'admin.stats.openReports', '/admin/reports.html'],
    ].map(([i, v, k, href]) => `<${href ? `a href="${href}"` : 'div'} class="card stat">
        <span class="value">${escapeHtml(v)}</span><span class="label">${i} ${escapeHtml(t(k))}</span></${href ? 'a' : 'div'}>`).join('');
    lineChart($('#chart-reg'), { ...data.registrations, label: t('admin.charts.registrations') });
    barChart($('#chart-jobs'), { ...data.jobs_weekly, label: t('admin.charts.jobsWeekly') });
    pieChart($('#chart-roles'), { ...data.roles, names: data.roles.labels.map((r) => t('role.' + r)), label: t('admin.charts.roles') });
    doughnutChart($('#chart-apps'), { ...data.applications_status, names: data.applications_status.labels.map((s) => t('status.' + s)), label: t('admin.charts.applications') });
  };

  async function load() {
    cards.innerHTML = skeletonCards(4);
    try { data = await api.get(`/admin/stats?range=${range.value}d`); draw(); }
    catch (e) { showToast(errorMessage(e), 'error'); }
  }
  range.addEventListener('change', load);
  document.addEventListener('languagechange', draw);
  await load();
}
