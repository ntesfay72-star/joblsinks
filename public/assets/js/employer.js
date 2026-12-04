import { api, downloadFile } from '/assets/js/api.js';
import { JOB_TYPES } from '/assets/js/filters.js';
import { currencyList, getDefaultCurrency } from '/assets/js/i18n.js';
import {
  initPage, $, $$, escapeHtml, formatDate, formatSalary, showToast, errorMessage, skeletonCards,
  emptyState, openModal, observeLazy, avatarImg, initials, t, applyTranslations,
} from '/assets/js/utils.js';

const LEVELS = ['entry', 'mid', 'senior', 'lead'];
const STATUSES = ['pending', 'reviewed', 'accepted', 'rejected'];
const badge = (s) => `<span class="badge badge-${s}">${escapeHtml(t('status.' + s))}</span>`;

/* Normalize South Sudan local numbers and international numbers for WhatsApp wa.me. */
function normalizeEmployerWhatsapp(value) {
  let digits = String(value || '').replace(/\D/g, '');
  if (digits.startsWith('00')) digits = digits.slice(2);
  // South Sudan local mobile: 09XXXXXXXX -> 2119XXXXXXXX.
  if (digits.length === 13 && digits.startsWith('2110')) digits = '211' + digits.slice(4);
  else if (digits.length === 10 && digits.startsWith('0')) digits = '211' + digits.slice(1);
  // National significant number without trunk prefix: 9XXXXXXXX -> 2119XXXXXXXX.
  else if (digits.length === 9 && digits.startsWith('9')) digits = '211' + digits;
  return digits;
}
function isValidEmployerWhatsapp(value) {
  return /^\d{7,15}$/.test(String(value || ''));
}

/* ---------------- Post / edit job (draft | publish | close) ---------------- */
async function postJobPage() {
  const form = $('#job-form');
  const editId = Number(new URLSearchParams(location.search).get('id')) || null;
  let categories = [];
  try { categories = (await api.get('/categories')).data; } catch { /* empty select */ }

  const fillOptions = () => {
    const cat = form.category_id.value, typ = form.job_type.value, lvl = form.experience_level.value;
    form.category_id.innerHTML = categories.map((c) => `<option value="${c.id}">${c.icon} ${escapeHtml(c.name)}</option>`).join('');
    form.job_type.innerHTML = JOB_TYPES.map((x) => `<option value="${x}">${escapeHtml(t('jobtypes.' + x))}</option>`).join('');
    form.experience_level.innerHTML = LEVELS.map((x) => `<option value="${x}">${escapeHtml(t('levels.' + x))}</option>`).join('');
    if (cat) form.category_id.value = cat;
    if (typ) form.job_type.value = typ;
    if (lvl) form.experience_level.value = lvl;
  };
  fillOptions();
  document.addEventListener('languagechange', fillOptions);
  // currency dropdown: active currencies, defaulting to the site default (a job keeps its own currency; viewers see a converted hint)
  form.currency.innerHTML = currencyList().map((c) => `<option value="${c.code}">${c.code} — ${escapeHtml(c.name)}</option>`).join('');
  form.currency.value = getDefaultCurrency();

  const whatsappInput = form.querySelector('[name="whatsapp_number"]');

  const setField = (name, value) => {
    const field = form.elements.namedItem(name);
    if (field && value !== undefined && value !== null && value !== '') field.value = value;
  };
  const jobFields = ['title', 'description', 'category_id', 'location', 'salary_min', 'salary_max', 'currency', 'job_type', 'experience_level', 'deadline', 'whatsapp_number'];

  if (editId) {
    $('#page-title').dataset.i18n = 'employer.editTitle';
    document.querySelectorAll('[data-edit-only]').forEach((el) => el.classList.remove('hidden'));
    applyTranslations();
    try {
      const j = (await api.get(`/jobs/${editId}`, { fresh: true })).data;
      jobFields.forEach((k) => setField(k, j[k]));
      $('#current-status').innerHTML = badge(j.status);
    } catch (err) { showToast(errorMessage(err), 'error'); return; }
  } else {
    // Prefill from the employer's newest job; if none exists, use available profile details.
    try {
      const previous = await api.get('/jobs?mine=1&limit=1', { fresh: true, noRedirect: true });
      const lastJob = previous?.data?.[0];
      if (lastJob) {
        jobFields.forEach((k) => setField(k, lastJob[k]));
        // Do not carry the previous title or description into a new vacancy.
        setField('title', ''); setField('description', '');
      } else {
        const profile = await api.get('/profile', { fresh: true, noRedirect: true });
        const employer = profile?.user || {};
        setField('whatsapp_number', employer.phone || '');
        setField('location', employer.location || '');
      }
    } catch { /* New job form remains usable when profile/history is unavailable. */ }
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const action = e.submitter?.value || 'publish';
    const err = $('#form-error');
    err.textContent = '';
    const body = Object.fromEntries(new FormData(form).entries());
    body.contact_method = 'whatsapp';
    body.whatsapp_number = normalizeEmployerWhatsapp(body.whatsapp_number);
    body.status = { draft: 'draft', publish: 'active', close: 'closed' }[action]; // server decides pending vs active
    if (!body.title?.trim() || !body.description?.trim() || !body.location?.trim()) { err.textContent = t('employer.requiredFields'); return; }
    if (!isValidEmployerWhatsapp(body.whatsapp_number)) {
      err.textContent = t('employer.whatsappInvalid');
      whatsappInput.focus(); return;
    }
    if (body.salary_min && body.salary_max && Number(body.salary_min) > Number(body.salary_max)) { err.textContent = t('employer.salaryRange'); return; }
    $$('button[type=submit]', form).forEach((b) => { b.disabled = true; });
    try {
      const res = editId ? await api.put(`/jobs/${editId}`, body) : await api.post('/jobs', body);
      const key = action === 'draft' ? 'employer.draftSaved' : res.status === 'pending' ? 'employer.submittedForReview' : (editId ? 'employer.updated' : 'employer.posted');
      showToast(t(key), 'success');
      setTimeout(() => { location.href = '/employer/my-jobs.html'; }, 700);
    } catch (ex) {
      err.textContent = errorMessage(ex);
      $$('button[type=submit]', form).forEach((b) => { b.disabled = false; });
    }
  });
}

/* ---------------- My jobs + analytics ---------------- */
async function myJobsPage() {
  const root = $('#jobs-root');
  const summary = $('#summary');
  if (!root) {
    console.error('My Jobs page is missing #jobs-root. Check employer/my-jobs.html markup.');
    showToast('My Jobs page could not be initialized. Please refresh or contact support.', 'error');
    return;
  }
  root.innerHTML = skeletonCards(3);
  let rows = [];
  const rate = (j) => (j.views > 0 ? ((j.applicants / j.views) * 100).toFixed(1) + '%' : '—');

  const render = () => {
    const views = rows.reduce((s, j) => s + Number(j.views), 0);
    const apps = rows.reduce((s, j) => s + Number(j.applicants), 0);
    if (summary) summary.innerHTML = rows.length ? `
      <div class="card stat"><span class="value">${views}</span><span class="label">${escapeHtml(t('analytics.views'))}</span></div>
      <div class="card stat"><span class="value">${apps}</span><span class="label">${escapeHtml(t('analytics.applications'))}</span></div>
      <div class="card stat"><span class="value">${views ? ((apps / views) * 100).toFixed(1) + '%' : '—'}</span><span class="label">${escapeHtml(t('analytics.conversion'))}</span></div>` : '';
    if (!rows.length) {
      root.innerHTML = emptyState('📝', 'employer.noJobs', null, `<a class="btn" href="/employer/post-job.html">${escapeHtml(t('nav.postJob'))}</a>`);
      return;
    }
    root.innerHTML = `<div class="card table-wrap"><table class="data"><thead><tr>
      <th>${escapeHtml(t('employer.jobTitle'))}</th><th>${escapeHtml(t('employer.status'))}</th><th>${escapeHtml(t('analytics.views'))}</th>
      <th>${escapeHtml(t('jobs.applicants'))}</th><th>${escapeHtml(t('analytics.conversion'))}</th><th></th></tr></thead><tbody>` +
      rows.map((j) => `<tr data-id="${j.id}">
        <td><a href="/job-details.html?id=${j.id}" dir="auto">${escapeHtml(j.title)}</a>
          <div class="muted">${escapeHtml(j.location)} · ${escapeHtml(formatSalary(j.salary_min, j.salary_max, j.currency))} · ${escapeHtml(formatDate(j.created_at))}</div></td>
        <td>${badge(j.status)}</td><td>${j.views}</td><td>${j.applicants}</td><td>${rate(j)}</td>
        <td class="row-btns">
          <a class="btn btn-ghost btn-sm" href="/employer/post-job.html?id=${j.id}">${escapeHtml(t('common.edit'))}</a>
          <button class="btn btn-danger btn-sm" type="button" data-action="delete" data-id="${j.id}">${escapeHtml(t('common.delete'))}</button></td></tr>`).join('') +
      '</tbody></table></div>';
  };
  const loadJobs = async () => {
    root.innerHTML = skeletonCards(3);
    if (summary) summary.replaceChildren();
    try {
      const response = await api.get('/jobs?mine=1&limit=50', { fresh: true, noRedirect: true });
      if (!response || !Array.isArray(response.data)) {
        throw new Error('The server returned an invalid jobs response. Please try again.');
      }
      rows = response.data;
      render();
    } catch (err) {
      if (summary) summary.replaceChildren();
      root.innerHTML = emptyState('⚠️', 'errors.generic', null, `<p class="muted small">${escapeHtml(errorMessage(err))}</p><button class="btn btn-ghost" type="button" data-action="retry-load">${escapeHtml(t('common.retry'))}</button>`);
      showToast(errorMessage(err), 'error');
    }
  };
  await loadJobs();
  document.addEventListener('languagechange', render);
  document.addEventListener('currencychange', render);

  root.addEventListener('click', (e) => {
    const retry = e.target.closest('[data-action="retry-load"]');
    if (retry) { loadJobs(); return; }
    const b = e.target.closest('[data-action="delete"]');
    if (!b) return;
    const id = b.dataset.id;
    const m = openModal(`<h2>${escapeHtml(t('common.delete'))}</h2><p>${escapeHtml(t('employer.confirmDelete'))}</p>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button class="btn btn-ghost" type="button" data-x="cancel">${escapeHtml(t('common.cancel'))}</button>
        <button class="btn btn-danger" type="button" data-x="ok">${escapeHtml(t('common.delete'))}</button></div>`);
    $('[data-x="cancel"]', m.el).addEventListener('click', m.close);
    $('[data-x="ok"]', m.el).addEventListener('click', async (ev) => {
      ev.target.disabled = true;
      try {
        await api.del(`/jobs/${id}`);
        rows = rows.filter((r) => String(r.id) !== id);
        m.close(); render();
        showToast(t('employer.deleted'), 'success');
      } catch (err) { showToast(errorMessage(err), 'error'); ev.target.disabled = false; }
    });
  });
}

/* ---------------- Applicants: Kanban board + bulk actions ---------------- */
async function applicantsPage() {
  const select = $('#job-select');
  const board = $('#board');
  const bulkBar = $('#bulk-bar');
  let jobs = [];
  let apps = [];
  const selected = new Set();
  try {
    const response = await api.get('/jobs?mine=1&limit=50', { fresh: true });
    jobs = Array.isArray(response?.data) ? response.data : [];
  } catch (err) { showToast(errorMessage(err), 'error'); return; }

  const renderSelect = () => {
    const cur = select.value;
    select.innerHTML = `<option value="">${escapeHtml(t('employer.selectJob'))}</option>` +
      jobs.map((j) => `<option value="${j.id}">${escapeHtml(j.title)} (${j.applicants})</option>`).join('');
    select.value = cur;
  };

  const card = (a) => `<article class="kcard" draggable="true" data-id="${a.id}">
      <div class="kcard-top">
        <label class="kcheck"><input type="checkbox" data-action="select" ${selected.has(a.id) ? 'checked' : ''} aria-label="${escapeHtml(t('employer.selectApplicant', { name: a.name }))}"></label>
        ${a.has_avatar ? avatarImg(a.user_id, 'avatar sm') : `<span class="avatar sm ph" aria-hidden="true">${escapeHtml(initials(a.name))}</span>`}
        <div><strong dir="auto">${escapeHtml(a.name)}</strong><div class="muted small">${escapeHtml(a.email)}</div></div>
      </div>
      ${a.skills ? `<div class="small" dir="auto">${escapeHtml(a.skills)}</div>` : ''}
      ${a.cover_letter ? `<details class="small"><summary>${escapeHtml(t('employer.coverLetter'))}</summary><div class="cover" dir="auto">${escapeHtml(a.cover_letter)}</div></details>` : ''}
      <div class="kcard-foot">
        <small class="muted">${escapeHtml(formatDate(a.applied_at))}</small>
        <button class="btn btn-ghost btn-sm" type="button" data-action="resume" aria-label="${escapeHtml(t('employer.downloadResume'))}">📎</button>
        <select data-action="status" aria-label="${escapeHtml(t('employer.changeStatus'))}">${STATUSES.map((s) => `<option value="${s}" ${s === a.status ? 'selected' : ''}>${escapeHtml(t('status.' + s))}</option>`).join('')}</select>
      </div></article>`;

  const renderBoard = () => {
    if (!select.value) { board.innerHTML = emptyState('👥', 'employer.selectJob', null); bulkBar.classList.add('hidden'); return; }
    if (!apps.length) { board.innerHTML = emptyState('📭', 'employer.noApplicants', null); bulkBar.classList.add('hidden'); return; }
    board.innerHTML = `<div class="kanban">${STATUSES.map((s) => {
      const col = apps.filter((a) => a.status === s);
      return `<section class="kcol" data-status="${s}" aria-label="${escapeHtml(t('status.' + s))}">
        <h3>${badge(s)} <span class="count">${col.length}</span></h3>
        <div class="kcol-body" data-drop="${s}">${col.map(card).join('') || `<p class="muted small kempty">${escapeHtml(t('employer.dropHere'))}</p>`}</div></section>`;
    }).join('')}</div>`;
    observeLazy(board);
    updateBulk();
  };

  const updateBulk = () => {
    bulkBar.classList.toggle('hidden', selected.size === 0);
    $('#bulk-count').textContent = t('employer.selectedCount', { n: selected.size });
  };

  const loadApps = async () => {
    selected.clear();
    if (!select.value) { apps = []; renderBoard(); return; }
    board.innerHTML = skeletonCards(3);
    try {
      const response = await api.get(`/applications/job/${select.value}?all=1`, { fresh: true });
      apps = Array.isArray(response?.data) ? response.data : [];
      renderBoard();
    }
    catch (err) { board.innerHTML = emptyState('⚠️', 'errors.generic', null); showToast(errorMessage(err), 'error'); }
  };

  /** Optimistic status change for one or many applications; rolls back on failure. */
  async function setStatus(ids, status) {
    const before = apps.map((a) => ({ ...a }));
    apps.forEach((a) => { if (ids.includes(a.id)) a.status = status; });
    renderBoard();
    try {
      if (ids.length === 1) await api.patch(`/applications/${ids[0]}`, { status });
      else await api.patch('/applications/bulk', { ids, status });
      showToast(t('employer.statusUpdated'), 'success', 2200);
    } catch (err) { apps = before; renderBoard(); showToast(errorMessage(err), 'error'); }
  }

  renderSelect();
  const pre = new URLSearchParams(location.search).get('job');
  if (pre && jobs.some((j) => String(j.id) === pre)) select.value = pre;
  await loadApps();

  select.addEventListener('change', () => {
    const p = new URLSearchParams(location.search);
    if (select.value) p.set('job', select.value); else p.delete('job');
    history.replaceState(null, '', location.pathname + (p.toString() ? '?' + p : ''));
    loadApps();
  });
  document.addEventListener('languagechange', () => { renderSelect(); renderBoard(); });

  // --- drag & drop (HTML5). Touch devices use the status <select> on each card.
  let dragId = null;
  board.addEventListener('dragstart', (e) => {
    const c = e.target.closest('.kcard');
    if (!c) return;
    dragId = Number(c.dataset.id);
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', String(dragId));
    c.classList.add('dragging');
  });
  board.addEventListener('dragend', (e) => { e.target.closest?.('.kcard')?.classList.remove('dragging'); $$('.kcol.over', board).forEach((c) => c.classList.remove('over')); });
  board.addEventListener('dragover', (e) => {
    const col = e.target.closest('.kcol');
    if (!col || dragId == null) return;
    e.preventDefault();
    $$('.kcol.over', board).forEach((c) => c !== col && c.classList.remove('over'));
    col.classList.add('over');
  });
  board.addEventListener('drop', (e) => {
    const col = e.target.closest('.kcol');
    if (!col || dragId == null) return;
    e.preventDefault();
    const a = apps.find((x) => x.id === dragId);
    const status = col.dataset.status;
    const id = dragId;
    dragId = null;
    if (a && a.status !== status) setStatus([id], status);
    else renderBoard();
  });

  board.addEventListener('change', (e) => {
    const card = e.target.closest('.kcard');
    if (!card) return;
    const id = Number(card.dataset.id);
    if (e.target.matches('[data-action="select"]')) { e.target.checked ? selected.add(id) : selected.delete(id); updateBulk(); }
    if (e.target.matches('[data-action="status"]')) setStatus([id], e.target.value);
  });
  board.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-action="resume"]');
    if (!b) return;
    b.disabled = true;
    try { await downloadFile(`/applications/${b.closest('.kcard').dataset.id}/resume`); }
    catch (err) { showToast(errorMessage(err), 'error'); }
    finally { b.disabled = false; }
  });

  bulkBar.addEventListener('click', (e) => {
    const b = e.target.closest('[data-bulk]');
    if (!b) return;
    if (b.dataset.bulk === 'clear') { selected.clear(); renderBoard(); return; }
    const ids = [...selected];
    selected.clear();
    setStatus(ids, b.dataset.bulk);
  });
}

const page = document.body.dataset.page;
const ok = await initPage({ role: 'employer' });
if (ok) {
  if (page === 'post-job') await postJobPage();
  if (page === 'my-jobs') await myJobsPage();
  if (page === 'applicants') await applicantsPage();
  applyTranslations();
}
