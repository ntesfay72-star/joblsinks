import { api, getUser, updateStoredUser, downloadFile, fetchBlob } from '/assets/js/api.js';
import { initTabs } from '/assets/js/tabs.js';
import { currencyList, getCurrency, setCurrency } from '/assets/js/i18n.js';
import {
  initPage, $, escapeHtml, formatDate, formatSalary, showToast, errorMessage, skeletonCards, emptyState,
  loadScript, observeLazy, avatarUrl, t, applyTranslations,
} from '/assets/js/utils.js';

const statusBadge = (s) => `<span class="badge badge-${s}">${escapeHtml(t('status.' + s))}</span>`;
const CATEGORY_BY_ROLE = { seeker: ['applications', 'job_alerts', 'reminders'], employer: ['employer'] };
const JSPDF = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';

function timeline(history) {
  return `<ol class="timeline" aria-label="${escapeHtml(t('applications.timeline'))}">${history.map((h) =>
    `<li><span class="dot dot-${h.status}" aria-hidden="true"></span><strong>${escapeHtml(t('status.' + h.status))}</strong>
      <small class="muted">${escapeHtml(formatDate(h.at))}</small></li>`).join('')}</ol>`;
}

const miniJob = (j) => `<li><a class="mini-job" href="/job-details.html?id=${j.id}">
    <strong dir="auto">${escapeHtml(j.title)}</strong>
    <span class="muted">${escapeHtml(j.company)} · ${escapeHtml(j.location)} · ${escapeHtml(formatSalary(j.salary_min, j.salary_max, j.currency))}</span>
    ${Number.isFinite(Number(j.match_score)) ? `<small class="muted">${Number(j.match_score)}% profile match${j.match_reason ? ` · ${escapeHtml(j.match_reason)}` : ''}</small>` : ''}</a></li>`;

/* ---------------- Dashboard (seeker) ---------------- */
async function dashboardPage() {
  const cards = $('#stat-grid');
  cards.innerHTML = skeletonCards(3);
  $('#recs').innerHTML = skeletonCards(1);
  $('#recent-viewed').innerHTML = skeletonCards(1);
  const data = { apps: [], appsTotal: 0, savedTotal: 0, user: getUser(), recs: [], reason: '', viewed: [] };

  const render = () => {
    const u = data.user;
    $('#welcome').textContent = t('dashboard.welcome', { name: u.name });
    cards.innerHTML = `
      <div class="card stat"><span class="value">${data.appsTotal}</span><span class="label">${escapeHtml(t('dashboard.applications'))}</span></div>
      <div class="card stat"><span class="value">${data.savedTotal}</span><span class="label">${escapeHtml(t('dashboard.savedJobs'))}</span></div>
      <div class="card stat"><span class="value">${u.completion ?? 0}%</span><span class="label">${escapeHtml(t('dashboard.profileCompletion'))}</span>
        <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${u.completion ?? 0}"><span style="width:${u.completion ?? 0}%"></span></div></div>`;
    $('#recent').innerHTML = data.apps.length
      ? `<div class="table-wrap"><table class="data"><thead><tr><th>${escapeHtml(t('applications.job'))}</th><th>${escapeHtml(t('applications.company'))}</th><th>${escapeHtml(t('applications.appliedOn'))}</th><th>${escapeHtml(t('employer.status'))}</th></tr></thead><tbody>` +
        data.apps.slice(0, 5).map((a) => `<tr><td><a href="/job-details.html?id=${a.job_id}">${escapeHtml(a.title)}</a></td><td>${escapeHtml(a.company)}</td><td>${escapeHtml(formatDate(a.applied_at))}</td><td>${statusBadge(a.status)}</td></tr>`).join('') +
        '</tbody></table></div>'
      : emptyState('📄', 'applications.empty', 'applications.emptyHint', `<a class="btn" href="/index.html">${escapeHtml(t('nav.searchJobs'))}</a>`);
    $('#recs').innerHTML = data.recs.length
      ? `<ul class="mini-list">${data.recs.map(miniJob).join('')}</ul>`
      : `<p class="muted">${escapeHtml(t(data.reason === 'no_skills' ? 'dashboard.recsNoSkills' : 'dashboard.recsEmpty'))}</p>
         ${data.reason === 'no_skills' ? `<a class="btn btn-outline btn-sm" href="/profile.html">${escapeHtml(t('nav.profile'))}</a>` : ''}`;
    $('#recent-viewed').innerHTML = data.viewed.length
      ? `<ul class="mini-list">${data.viewed.map(miniJob).join('')}</ul>`
      : `<p class="muted">${escapeHtml(t('dashboard.recentEmpty'))}</p>`;
  };

  try {
    const [a, s, p, r, v] = await Promise.all([
      api.get('/applications?limit=5'), api.get('/saved-jobs?limit=1'), api.get('/profile'),
      api.get('/me/recommendations'), api.get('/me/recent'),
    ]);
    Object.assign(data, { apps: a.data, appsTotal: a.total, savedTotal: s.total, user: p.user, recs: r.data, reason: r.reason || '', viewed: v.data });
    updateStoredUser({ ...getUser(), ...p.user });
    render();
  } catch (err) { showToast(errorMessage(err), 'error'); }
  document.addEventListener('languagechange', render);
  document.addEventListener('currencychange', render);
}

/* ---------------- Applications (seeker) ---------------- */
async function applicationsPage() {
  const root = $('#apps-root');
  root.innerHTML = skeletonCards(3);
  let rows = [];
  let hasMore = false;
  let page = 1;
  let status = new URLSearchParams(location.search).get('status') || '';
  const more = $('#load-more');
  const TAB_IDS = ['', 'pending', 'reviewed', 'accepted', 'rejected', 'withdrawn'];
  if (!TAB_IDS.includes(status)) status = '';
  const tabList = () => TAB_IDS.map((id) => ({ id, label: t(id ? 'status.' + id : 'applications.tabAll') }));
  const tabs = initTabs($('#app-tabs'), {
    tabs: tabList(), active: status, ariaLabel: t('applications.title'),
    onChange: (id) => {
      status = id;
      const p = new URLSearchParams(location.search);
      id ? p.set('status', id) : p.delete('status');
      history.replaceState(null, '', location.pathname + (p.toString() ? `?${p}` : ''));
      root.innerHTML = skeletonCards(3);
      load(1).catch((e) => showToast(errorMessage(e), 'error'));
    },
  });

  const render = () => {
    if (!rows.length) {
      root.innerHTML = status
        ? emptyState('📄', 'applications.emptyTab', 'applications.emptyTabHint', `<button class="btn btn-ghost" type="button" data-tab-all>${escapeHtml(t('applications.tabAll'))}</button>`)
        : emptyState('📄', 'applications.empty', 'applications.emptyHint', `<a class="btn" href="/index.html">${escapeHtml(t('nav.searchJobs'))}</a>`);
    } else {
      root.innerHTML = rows.map((a) => `<article class="card app-card">
        <div class="app-top"><div><h3><a href="/job-details.html?id=${a.job_id}" dir="auto">${escapeHtml(a.title)}</a></h3>
          <p class="muted">${escapeHtml(a.company)} · 📍 ${escapeHtml(a.location)} · ${escapeHtml(t('applications.appliedOn'))} ${escapeHtml(formatDate(a.applied_at))}</p></div>
          ${statusBadge(a.status)}</div>${timeline(a.history || [])}
          ${['pending', 'reviewed'].includes(a.status) ? `<div class="actions"><span></span><button class="btn btn-ghost btn-sm" type="button" data-withdraw="${a.id}">${escapeHtml(t('applications.withdraw'))}</button></div>` : ''}</article>`).join('');
    }
    more.hidden = !hasMore;
  };

  async function load(p) {
    const res = await api.get(`/applications?page=${p}&limit=20${status ? '&status=' + status : ''}`, { fresh: true });
    rows = p === 1 ? res.data : rows.concat(res.data);
    hasMore = res.hasMore; page = p;
    render();
  }
  try { await load(1); } catch (err) { root.innerHTML = emptyState('⚠️', 'errors.generic', null); showToast(errorMessage(err), 'error'); }
  more.addEventListener('click', async () => { more.disabled = true; try { await load(page + 1); } catch (e) { showToast(errorMessage(e), 'error'); } more.disabled = false; });
  root.addEventListener('click', async (e) => {
    if (e.target.closest('[data-tab-all]')) { tabs.setActive(''); status = ''; history.replaceState(null, '', location.pathname); load(1); return; }
    const b = e.target.closest('[data-withdraw]');
    if (!b) return;
    if (!window.confirm(t('applications.withdrawConfirm'))) return;
    b.disabled = true;
    try {
      await api.post(`/applications/${b.dataset.withdraw}/withdraw`, {});
      showToast(t('applications.withdrawn'), 'success');
      await load(1);
    } catch (err) { showToast(errorMessage(err), 'error'); b.disabled = false; }
  });
  document.addEventListener('languagechange', () => { tabs.setTabs(tabList()); render(); });

  // Client-side PDF export (jsPDF from cdnjs, loaded on demand). Uses English column labels:
  // jsPDF's built-in fonts have no Ethiopic glyphs.
  $('#export-pdf').addEventListener('click', async (e) => {
    const btn = e.currentTarget;
    btn.disabled = true;
    try {
      let all = [], p = 1, res;
      do { res = await api.get(`/applications?page=${p++}&limit=50`); all = all.concat(res.data); } while (res.hasMore && p < 20);
      if (!all.length) { showToast(t('applications.empty'), 'info'); return; }
      await loadScript(JSPDF);
      const doc = new window.jspdf.jsPDF({ unit: 'pt', format: 'a4' });
      let y = 56;
      doc.setFontSize(16); doc.text('My applications', 40, y); y += 8;
      doc.setFontSize(9); doc.setTextColor(120); doc.text(`${getUser().name} - ${new Date().toLocaleDateString('en-US')}`, 40, y += 14);
      doc.setTextColor(0); doc.setFontSize(10); y += 12;
      const line = (cols, bold) => {
        if (y > 790) { doc.addPage(); y = 50; }
        doc.setFont('helvetica', bold ? 'bold' : 'normal');
        [[0, 200], [210, 120], [340, 90], [440, 80]].forEach(([x, w], i) => doc.text(doc.splitTextToSize(String(cols[i]), w)[0] || '', 40 + x, y));
        y += 16;
      };
      line(['Job', 'Company', 'Applied', 'Status'], true);
      all.forEach((a) => line([a.title, a.company, (a.applied_at || '').slice(0, 10), a.status]));
      doc.save('applications.pdf');
    } catch (err) { showToast(errorMessage(err), 'error'); }
    finally { btn.disabled = false; }
  });
}

/* ---------------- Profile (any role) ---------------- */
async function profilePage() {
  const form = $('#profile-form');
  let user;
  try { user = (await api.get('/profile')).user; }
  catch (err) { showToast(errorMessage(err), 'error'); return; }

  document.querySelectorAll('[data-only]').forEach((el) => { el.classList.toggle('hidden', el.dataset.only !== user.role); });
  let previewUrl = null;

  const showAvatar = () => {
    const box = $('#avatar-box');
    box.innerHTML = user.avatar
      ? `<img class="avatar xl" src="${avatarUrl(user.id)}?v=${Date.now()}" alt="${escapeHtml(t('profile.photo'))}" width="96" height="96">`
      : `<span class="avatar xl ph" aria-hidden="true">${user.role === 'employer' ? '🏢' : '👤'}</span>`;
  };

  const showChecklist = () => {
    $('#checklist').innerHTML = Object.entries(user.checklist || {}).map(([k, done]) =>
      `<li class="${done ? 'done' : ''}"><span aria-hidden="true">${done ? '✅' : '⬜'}</span> ${escapeHtml(t('profile.check.' + k))}</li>`).join('');
  };

  async function showPreview() {
    const box = $('#resume-preview');
    if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
    box.innerHTML = '';
    if (user.role !== 'seeker' || !user.resume) return;
    if (!/\.pdf$/i.test(user.resume)) { box.innerHTML = `<p class="muted">${escapeHtml(t('profile.noPreview'))}</p>`; return; }
    try {
      const { blob } = await fetchBlob('/profile/resume');
      previewUrl = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
      box.innerHTML = `<iframe class="resume-frame" src="${previewUrl}" title="${escapeHtml(t('profile.preview'))}"></iframe>`;
    } catch { /* preview is optional */ }
  }

  const fill = () => {
    form.name.value = user.name || '';
    form.email.value = user.email || '';
    form.phone.value = user.phone || '';
    form.bio.value = user.bio || '';
    form.skills.value = user.skills || '';
    form.company_name.value = user.company_name || '';
    form.company_description.value = user.company_description || '';
    form.website.value = user.website || '';
    $('#completion-value').textContent = `${user.completion}%`;
    $('#completion-bar').style.width = `${user.completion}%`;
    $('#completion-bar').parentElement.setAttribute('aria-valuenow', String(user.completion));
    $('#resume-status').textContent = user.resume ? t('profile.hasResume') : t('profile.noResume');
    $('#download-resume').classList.toggle('hidden', !user.resume);
    showAvatar(); showChecklist();
  };
  fill();
  showPreview();
  document.addEventListener('languagechange', () => { fill(); });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!form.name.value.trim()) { showToast(t('auth.nameRequired'), 'error'); return; }
    if (form.website.value.trim() && !/^https?:\/\//i.test(form.website.value.trim())) { showToast(t('profile.websiteInvalid'), 'error'); return; }
    const btn = $('button[type=submit]', form);
    btn.disabled = true;
    try {
      const res = await api.put('/profile', {
        name: form.name.value.trim(), phone: form.phone.value.trim(), bio: form.bio.value.trim(), skills: form.skills.value.trim(),
        company_name: form.company_name.value.trim(), company_description: form.company_description.value.trim(),
        website: form.website.value.trim(),
      });
      user = res.user;
      updateStoredUser({ ...getUser(), ...user });
      fill();
      showToast(t('profile.savedToast'), 'success');
    } catch (err) { showToast(errorMessage(err), 'error'); }
    finally { btn.disabled = false; }
  });

  $('#avatar-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const file = e.target.avatar.files[0];
    if (!file) { showToast(t('profile.chooseImage'), 'error'); return; }
    if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size > 2 * 1024 * 1024) { showToast(t('profile.imageInvalid'), 'error'); return; }
    const fd = new FormData();
    fd.append('avatar', file);
    const btn = $('button[type=submit]', e.target);
    btn.disabled = true;
    try {
      await api.upload('/profile/avatar', fd);
      user = (await api.get('/profile')).user;
      updateStoredUser({ ...getUser(), ...user });
      fill(); e.target.reset();
      showToast(t('profile.photoUpdated'), 'success');
    } catch (err) { showToast(errorMessage(err), 'error'); }
    finally { btn.disabled = false; }
  });

  $('#resume-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const file = e.target.resume.files[0];
    if (!file) { showToast(t('jobs.resumeRequired'), 'error'); return; }
    if (!/\.(pdf|docx?)$/i.test(file.name)) { showToast(t('jobs.resumeType'), 'error'); return; }
    if (file.size > 5 * 1024 * 1024) { showToast(t('jobs.resumeSize'), 'error'); return; }
    const fd = new FormData();
    fd.append('resume', file);
    const btn = $('button[type=submit]', e.target);
    btn.disabled = true;
    try {
      await api.upload('/profile/resume', fd);
      user = (await api.get('/profile')).user;
      updateStoredUser({ ...getUser(), ...user });
      fill(); showPreview();
      e.target.reset();
      showToast(t('profile.resumeUploaded'), 'success');
    } catch (err) { showToast(errorMessage(err), 'error'); }
    finally { btn.disabled = false; }
  });

  emailSettings(() => user, (u) => { user = u; updateStoredUser({ ...getUser(), ...u }); });

  $('#download-resume').addEventListener('click', async () => {
    try { await downloadFile('/profile/resume'); } catch (err) { showToast(errorMessage(err), 'error'); }
  });
}

const page = document.body.dataset.page;
const ok = await initPage({ role: page === 'profile' ? 'any' : 'seeker' });
if (ok) {
  if (page === 'dashboard') await dashboardPage();
  if (page === 'applications') await applicationsPage();
  if (page === 'profile') await profilePage();
  observeLazy();
  applyTranslations();
}

/* ---------------- Email settings (profile page) ---------------- */

function emailSettings(getU, setU) {
  const card = $('#email-settings');
  if (!card || !getU()) return;
  const refresh = async () => { setU((await api.get('/profile', { fresh: true })).user); paint(); };

  function paint() {
    const u = getU();
    $('#es-email').textContent = u.email;
    const verified = Number(u.email_verified) === 1;
    const v = $('#es-verified');
    v.textContent = t(verified ? 'emailSettings.verified' : 'emailSettings.unverified');
    v.className = `badge ${verified ? 'badge-accepted' : 'badge-pending'}`;
    $('#es-resend').classList.toggle('hidden', verified && !u.pending_email);
    const pend = $('#es-pending');
    pend.classList.toggle('hidden', !u.pending_email);
    if (u.pending_email) pend.textContent = t('emailSettings.pending', { email: u.pending_email });

    const cats = CATEGORY_BY_ROLE[u.role] || [];
    $('#es-toggles').innerHTML = cats.map((c) => `<label class="check"><input type="checkbox" name="${c}" ${u.notify_prefs?.[c] !== false ? 'checked' : ''}>
      <span><strong>${escapeHtml(t('emailSettings.cat.' + c))}</strong><br><small class="muted">${escapeHtml(t('emailSettings.catHint.' + c))}</small></span></label>`).join('');
    $('#es-digest').innerHTML = ['instant', 'daily', 'weekly', 'off'].map((f) => `<option value="${f}" ${u.digest_frequency === f ? 'selected' : ''}>${escapeHtml(t('emailSettings.freq.' + f))}</option>`).join('');
    $('#es-currency').innerHTML = currencyList().map((c) => `<option value="${c.code}">${c.code} — ${escapeHtml(c.name)}</option>`).join('');
    $('#es-currency').value = u.preferred_currency || getCurrency();
  }
  paint();
  document.addEventListener('languagechange', paint);

  $('#es-resend').addEventListener('click', async (e) => {
    e.currentTarget.disabled = true;
    try { await api.post('/auth/send-verification', {}); showToast(t('emailSettings.sent'), 'success'); }
    catch (err) { showToast(err.status === 429 ? t('emailSettings.wait') : errorMessage(err), 'error'); }
    setTimeout(() => { e.currentTarget.disabled = false; }, 60000);
  });

  $('#es-change').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target;
    if (!f.email.value.trim() || !f.password.value) { showToast(t('errors.required'), 'error'); return; }
    const btn = $('button[type=submit]', f);
    btn.disabled = true;
    try {
      await api.post('/auth/change-email', { email: f.email.value.trim(), password: f.password.value });
      f.reset();
      showToast(t('emailSettings.changeSent'), 'success');
      await refresh();
    } catch (err) { showToast(err.status === 403 ? t('emailSettings.wrongPassword') : errorMessage(err), 'error'); }
    finally { btn.disabled = false; }
  });

  $('#es-prefs').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.target;
    const u = getU();
    const prefs = {};
    (CATEGORY_BY_ROLE[u.role] || []).forEach((c) => { prefs[c] = !!f.elements[c]?.checked; });
    const btn = $('button[type=submit]', f);
    btn.disabled = true;
    try {
      const body = { notify_prefs: prefs };
      if (u.role === 'seeker') body.digest_frequency = f.digest_frequency.value;
      await api.put('/profile/email-settings', body);
      if (f.currency.value && f.currency.value !== getCurrency()) setCurrency(f.currency.value);
      else if (f.currency.value) await api.put('/profile/preferred-currency', { currency: f.currency.value });
      await refresh();
      showToast(t('profile.savedToast'), 'success');
    } catch (err) { showToast(errorMessage(err), 'error'); }
    finally { btn.disabled = false; }
  });
}
