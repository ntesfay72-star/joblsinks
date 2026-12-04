// Job details: apply (optimistic), save, share (WhatsApp/Telegram/copy), report, view tracking.
import { api, getUser } from '/assets/js/api.js';
import {
  initPage, $, escapeHtml, salaryHtml, formatDate, showToast, errorMessage, skeletonCards, emptyState,
  openModal, observeLazy, avatarImg, t, applyTranslations,
} from '/assets/js/utils.js';

const user = getUser();
const id = Number(new URLSearchParams(location.search).get('id'));
const root = $('#job-root');
let job = null;

function shareLinks() {
  const url = location.origin + `/job-details.html?id=${id}`;
  const text = `${job.title} – ${job.company}`;
  return {
    url,
    wa: `https://wa.me/?text=${encodeURIComponent(text + ' ' + url)}`,
    tg: `https://t.me/share/url?url=${encodeURIComponent(url)}&text=${encodeURIComponent(text)}`,
  };
}

function render() {
  document.title = `${job.title} · ${t('brand')}`;
  const closed = job.status !== 'active' || (job.deadline && job.deadline < new Date().toISOString().slice(0, 10));
  const s = shareLinks();
  let actions = '';
  const canWhatsapp = /^\d{7,15}$/.test(String(job.whatsapp_number || '').replace(/[^0-9]/g, ''));
  const whatsappNumber = String(job.whatsapp_number || '').replace(/[^0-9]/g, '');
  const whatsappUrl = canWhatsapp
    ? `https://wa.me/${whatsappNumber}?text=${encodeURIComponent(`Hello, I saw your job post for ${job.title} on JOB LINKS and would like to know more.`)}`
    : '';
  if (!closed && canWhatsapp) {
    actions += `<a class="btn" style="background:#168a52;color:#fff" href="${whatsappUrl}" target="_blank" rel="noopener noreferrer">${escapeHtml(t('jobs.chatOnWhatsApp'))}</a>`;
  } else if (!closed) {
    actions += '<p class="hint">The employer has not provided a valid WhatsApp contact number yet.</p>';
  }
  const report = user ? `<button class="btn btn-ghost btn-sm" type="button" data-action="report">🚩 ${escapeHtml(t('report.open'))}</button>` : '';
  const site = job.website ? `<li><span class="muted">${escapeHtml(t('profile.website'))}</span><a href="${escapeHtml(job.website)}" target="_blank" rel="noopener noreferrer nofollow">${escapeHtml(job.website.replace(/^https?:\/\//, ''))}</a></li>` : '';

  root.innerHTML = `<a href="/index.html">← ${escapeHtml(t('jobs.back'))}</a>
    <div class="detail-grid" style="margin-block-start:12px">
      <article class="card">
        <div class="job-head">
          ${job.has_logo ? avatarImg(job.employer_id, 'avatar logo lg') : '<span class="avatar logo lg ph" aria-hidden="true">🏢</span>'}
          <div><div class="job-meta"><span>${escapeHtml(job.category_icon)} ${escapeHtml(job.category)}</span>
              <span class="badge badge-${job.status}">${escapeHtml(t('status.' + job.status))}</span></div>
            <h1 dir="auto">${escapeHtml(job.title)}</h1>
            <p class="muted">🏢 ${escapeHtml(job.company)} · 📍 ${escapeHtml(job.location)}</p></div>
        </div>
        <h2>${escapeHtml(t('jobs.description'))}</h2>
        <p class="description-body" dir="auto">${escapeHtml(job.description)}</p>
        ${job.company_description ? `<h2>${escapeHtml(t('jobs.aboutCompany'))}</h2><p class="description-body" dir="auto">${escapeHtml(job.company_description)}</p>` : ''}
      </article>
      <aside class="card">
        <ul class="detail-list">
          <li><span class="muted">${escapeHtml(t('jobs.salary'))}</span><strong>${salaryHtml(job.salary_min, job.salary_max, job.currency)}</strong></li>
          <li><span class="muted">${escapeHtml(t('filters.type'))}</span><strong>${escapeHtml(t('jobtypes.' + job.job_type))}</strong></li>
          <li><span class="muted">${escapeHtml(t('jobs.experience'))}</span><strong>${escapeHtml(t('levels.' + job.experience_level))}</strong></li>
          <li><span class="muted">${escapeHtml(t('jobs.deadline'))}</span><strong>${escapeHtml(formatDate(job.deadline))}</strong></li>
          <li><span class="muted">${escapeHtml(t('jobs.posted'))}</span><strong>${escapeHtml(formatDate(job.created_at))}</strong></li>
          ${site}
        </ul>
        <div style="margin-block-start:16px">${actions}</div>
        <div class="share" role="group" aria-label="${escapeHtml(t('share.title'))}">
          <span class="muted">${escapeHtml(t('share.title'))}</span>
          <a class="btn btn-ghost btn-sm" href="${s.wa}" target="_blank" rel="noopener noreferrer">WhatsApp</a>
          <a class="btn btn-ghost btn-sm" href="${s.tg}" target="_blank" rel="noopener noreferrer">Telegram</a>
          <button class="btn btn-ghost btn-sm" type="button" data-action="copy">🔗 ${escapeHtml(t('share.copy'))}</button>
          ${navigator.share ? `<button class="btn btn-ghost btn-sm" type="button" data-action="native-share">${escapeHtml(t('share.more'))}</button>` : ''}
        </div>
        <div style="margin-block-start:12px">${report}</div>
      </aside>
    </div>`;
  observeLazy(root);
}

async function copyLink() {
  const url = shareLinks().url;
  try { await navigator.clipboard.writeText(url); }
  catch {
    const ta = document.createElement('textarea');
    ta.value = url; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove();
  }
  showToast(t('share.copied'), 'success', 2200);
}

function openReport() {
  const m = openModal(`
    <h2>${escapeHtml(t('report.title'))}</h2>
    <form id="rep-form" novalidate>
      <div class="form-group"><label for="rep-reason">${escapeHtml(t('report.reason'))}</label>
        <select id="rep-reason" name="reason">${['spam', 'scam', 'inappropriate', 'duplicate', 'other']
          .map((r) => `<option value="${r}">${escapeHtml(t('report.reasons.' + r))}</option>`).join('')}</select></div>
      <div class="form-group"><label for="rep-details">${escapeHtml(t('report.details'))}</label>
        <textarea id="rep-details" name="details" maxlength="1000" dir="auto"></textarea></div>
      <div class="field-error" id="rep-error" role="alert"></div>
      <button class="btn btn-block" type="submit">${escapeHtml(t('common.submit'))}</button>
    </form>`);
  $('#rep-form', m.el).addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target, err = $('#rep-error', m.el), btn = $('button[type=submit]', f);
    btn.disabled = true;
    try {
      await api.post(`/jobs/${id}/report`, { reason: f.reason.value, details: f.details.value.trim() }, { keepCache: true });
      m.close();
      showToast(t('report.thanks'), 'success');
    } catch (ex) { err.textContent = ex.status === 409 ? t('report.already') : errorMessage(ex); btn.disabled = false; }
  });
}


async function main() {
  root.innerHTML = skeletonCards(1);
  if (!id) { root.innerHTML = emptyState('😕', 'jobs.notFound', null); return; }
  try { job = (await api.get(`/jobs/${id}`, { soft: true })).data; }
  catch {
    root.innerHTML = emptyState('😕', 'jobs.notFound', null, `<a class="btn" href="/index.html">${escapeHtml(t('jobs.back'))}</a>`);
    return;
  }
  render();
  // count the view (server de-duplicates per user/IP for 30 minutes); never blocks the UI
  api.post(`/jobs/${id}/view`, {}, { noRedirect: true, keepCache: true }).catch(() => {});

  document.addEventListener('languagechange', render);
  document.addEventListener('currencychange', render);

  root.addEventListener('click', async (e) => {
    const a = e.target.closest('[data-action]');
    if (!a) return;
    const act = a.dataset.action;
    if (act === 'report') openReport();
    else if (act === 'copy') copyLink();
    else if (act === 'native-share') navigator.share({ title: job.title, url: shareLinks().url }).catch(() => {});
    else if (act === 'toggle-save') {
      const was = job.saved;
      job.saved = !was; render(); // optimistic
      try {
        if (was) await api.del(`/jobs/${id}/save`); else await api.post(`/jobs/${id}/save`);
        showToast(t(job.saved ? 'jobs.savedToast' : 'jobs.unsavedToast'), 'success', 2200);
      } catch (err) { job.saved = was; render(); showToast(errorMessage(err), 'error'); }
    }
  });
}

const ok = await initPage({});
if (ok) { await main(); applyTranslations(); }
