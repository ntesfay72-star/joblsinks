// Job feed (infinite scroll, optimistic save, hover prefetch) and the saved-jobs page.
import { api, getUser, getToken } from '/assets/js/api.js';
import { initFilters, toQuery } from '/assets/js/filters.js';
import { createInfiniteScroll } from '/assets/js/infinite-scroll.js';
import { pickOne } from '/assets/js/bottom-sheet.js';
import {
  initPage, $, $$, escapeHtml, salaryHtml, formatDate, showToast, errorMessage, skeletonCards,
  emptyState, observeLazy, avatarImg, t, applyTranslations, debounce,
} from '/assets/js/utils.js';

const PAGE_SIZE = 10;
const MAX_RESTORE_PAGES = 5; // when loading ?page=N directly we fetch pages 1..N (capped)
const user = getUser();
const isSeeker = () => user?.role === 'seeker' && !!getToken();
const savedIds = new Set();

function whatsappCardLink(j) {
  const number = String(j.whatsapp_number || '').replace(/[^0-9]/g, '');
  const open = j.status === 'active' && (!j.deadline || j.deadline >= new Date().toISOString().slice(0, 10));
  if (!open || !/^\d{7,15}$/.test(number)) return '';
  const message = `Hello, I saw your job post for ${j.title} on JOB LINKS and would like to know more.`;
  const href = `https://wa.me/${number}?text=${encodeURIComponent(message)}`;
  return `<a class="job-whatsapp-link" href="${href}" target="_blank" rel="noopener noreferrer" aria-label="${escapeHtml(t('jobs.chatOnWhatsApp'))}"><span class="job-whatsapp-icon" aria-hidden="true">◉</span><span>${escapeHtml(t('jobs.chatOnWhatsApp'))}</span></a>`;
}

export function jobCard(j) {
  const saved = savedIds.has(j.id);
  const saveBtn = '';
  return `<article class="card job-card" data-id="${j.id}">
    <div class="job-head">
      ${j.has_logo ? avatarImg(j.employer_id, 'avatar logo') : `<span class="avatar logo ph" aria-hidden="true">🏢</span>`}
      <div><h3><a href="/job-details.html?id=${j.id}">${escapeHtml(j.title)}</a></h3>
        <div class="muted">${escapeHtml(j.company)} · 📍 ${escapeHtml(j.location)}</div></div>
    </div>
    <div class="job-meta"><span>${escapeHtml(j.category_icon)} ${escapeHtml(j.category)}</span>
      <span class="badge">${escapeHtml(t('jobtypes.' + j.job_type))}</span>
      <span class="badge">${escapeHtml(t('levels.' + j.experience_level))}</span>
      <span>💰 ${salaryHtml(j.salary_min, j.salary_max, j.currency)}</span></div>
    <p class="desc" dir="auto">${escapeHtml(j.description)}${j.description.length >= 220 ? '…' : ''}</p>
    ${whatsappCardLink(j)}
    <div class="actions"><span class="muted">${escapeHtml(t('jobs.posted'))} ${escapeHtml(formatDate(j.created_at))}</span>
      <span>${saveBtn} <a class="btn btn-sm" href="/job-details.html?id=${j.id}">${escapeHtml(t('common.view'))}</a></span></div>
  </article>`;
}

/** Optimistic save/unsave: flip the UI first, call the API, roll back + toast on failure. */
async function toggleSave(btn) {
  if (!isSeeker()) { return; }
  const id = Number(btn.dataset.id);
  const wasSaved = savedIds.has(id);
  const paint = (on) => {
    btn.setAttribute('aria-pressed', String(on));
    btn.setAttribute('aria-label', t(on ? 'jobs.unsave' : 'jobs.saveJob'));
    btn.textContent = `${on ? '★' : '☆'} ${t(on ? 'jobs.saved' : 'jobs.saveJob')}`;
  };
  wasSaved ? savedIds.delete(id) : savedIds.add(id);
  paint(!wasSaved);
  try {
    if (wasSaved) await api.del(`/jobs/${id}/save`); else await api.post(`/jobs/${id}/save`);
    showToast(t(wasSaved ? 'jobs.unsavedToast' : 'jobs.savedToast'), 'success', 2200);
  } catch (err) {
    wasSaved ? savedIds.add(id) : savedIds.delete(id); // roll back
    paint(wasSaved);
    showToast(errorMessage(err), 'error');
  }
}

/* ---------------- Home / feed ---------------- */
async function homePage() {
  const grid = $('#job-grid');
  const count = $('#results-count');
  const sentinel = $('#scroll-sentinel');
  const moreBtn = $('#load-more');
  const jobs = [];
  let state = null;
  let nextPage = 1;
  let total = 0;
  let seq = 0;
  let scroller = null;
  let ctl = null;

  if (isSeeker()) {
    try { (await api.get('/saved-jobs?ids=1')).data.forEach((i) => savedIds.add(i)); } catch { /* stars are optional */ }
  }

  const renderAll = () => {
    count.textContent = t('jobs.results', { n: total });
    if (!jobs.length) { grid.innerHTML = emptyState('🔍', 'jobs.noResults', 'jobs.noResultsHint'); return; }
    grid.innerHTML = jobs.map(jobCard).join('');
    observeLazy(grid);
  };
  // Guard against repeated API pages and duplicate imported/demo rows with identical visible content.
  const jobIdentity = (j) => [j.title, j.company, j.location, j.created_at, j.description, j.salary_min, j.salary_max, j.currency, j.job_type, j.experience_level].map((v) => String(v ?? '').trim().toLowerCase()).join('|');
  const seenJobIds = new Set();
  const uniqueRows = (rows) => rows.filter((j) => {
    const key = jobIdentity(j);
    if (seenJobIds.has(key)) return false;
    seenJobIds.add(key); return true;
  });
  const append = (rows) => {
    grid.querySelector('.empty')?.remove();
    const fresh = uniqueRows(rows);
    if (fresh.length) grid.insertAdjacentHTML('beforeend', fresh.map(jobCard).join(''));
    observeLazy(grid);
  };

  const fetchPage = (p) => api.get('/jobs?' + toQuery(state, PAGE_SIZE, p));

  /** (Re)load from page 1 (or 1..N when the URL asked for ?page=N). */
  const load = async (s) => {
    state = s;
    const mine = ++seq;
    jobs.length = 0;
    seenJobIds.clear();
    grid.setAttribute('aria-busy', 'true');
    grid.innerHTML = skeletonCards(4);
    moreBtn.hidden = true;
    try {
      const upTo = Math.min(Math.max(1, s.page), MAX_RESTORE_PAGES);
      const results = await Promise.all(Array.from({ length: upTo }, (_, i) => fetchPage(i + 1)));
      if (mine !== seq) return; // a newer filter change superseded this request
      results.forEach((r) => jobs.push(...uniqueRows(r.data))); 
      const last = results[results.length - 1];
      total = last.total;
      nextPage = upTo + 1;
      renderAll();
      scroller.setDone(!last.hasMore);
      if (last.hasMore) scroller.reset();
    } catch (err) {
      if (mine !== seq) return;
      grid.innerHTML = emptyState('⚠️', 'errors.generic', null);
      showToast(errorMessage(err), 'error');
    } finally { if (mine === seq) grid.removeAttribute('aria-busy'); }
  };

  const loadMore = async () => {
    if (!state || !ctl) return true; // first page not loaded yet (the sentinel can be visible while filters initialise)
    const mine = seq;
    grid.insertAdjacentHTML('beforeend', '<div class="sk-more" aria-hidden="true">' + skeletonCards(2) + '</div>');
    try {
      const res = await fetchPage(nextPage);
      if (mine !== seq) return false;
      const fresh = uniqueRows(res.data);
      jobs.push(...fresh);
      grid.querySelector('.sk-more')?.remove();
      if (fresh.length) { grid.insertAdjacentHTML('beforeend', fresh.map(jobCard).join('')); observeLazy(grid); }
      ctl.setPageInUrl(nextPage);
      nextPage += 1;
      return res.hasMore;
    } catch (e) {
      grid.querySelector('.sk-more')?.remove();
      showToast(errorMessage(e), 'error');
      throw e; // lets the scroller show the manual "Load more" button
    }
  };

  scroller = createInfiniteScroll({ sentinel, button: moreBtn, loadMore });
  ctl = await initFilters(load);
  await load({ ...ctl.state });

  // Event delegation: save buttons + hover prefetch of the details endpoint (desktop pointers only)
  grid.addEventListener('click', (e) => {
    const b = e.target.closest('[data-action="save"]');
    if (b) toggleSave(b);
  });
  if (matchMedia('(hover: hover)').matches) {
    const warm = debounce((id) => api.get(`/jobs/${id}`, { noRedirect: true }).catch(() => {}), 120);
    grid.addEventListener('mouseover', (e) => {
      const card = e.target.closest('.job-card');
      if (card && !card.dataset.warm) { card.dataset.warm = '1'; warm(card.dataset.id); }
    });
  }

  document.addEventListener('languagechange', renderAll);
  document.addEventListener('currencychange', renderAll);
  document.addEventListener('app:online', () => { if (!jobs.length) load({ ...ctl.state }); });
}

/* ---------------- Saved jobs ---------------- */
async function savedPage() {
  const grid = $('#job-grid');
  const sentinel = $('#scroll-sentinel');
  const moreBtn = $('#load-more');
  grid.innerHTML = skeletonCards(3);
  let rows = [];
  let page = 1;
  let sort = new URLSearchParams(location.search).get('sort') || 'newest';
  if (!['newest', 'salary_desc', 'salary_asc'].includes(sort)) sort = 'newest';
  const sortKey = { newest: 'filters.sortNewest', salary_desc: 'filters.sortSalaryDesc', salary_asc: 'filters.sortSalaryAsc' };
  const sortBtn = $('#saved-sort');
  const paintSort = () => { sortBtn.textContent = `${t('filters.sort')}: ${t(sortKey[sort])}`; };
  paintSort();

  const cardHtml = (j) => `<article class="card job-card" data-id="${j.id}">
      <div class="job-meta"><span>${escapeHtml(j.category_icon)} ${escapeHtml(j.category)}</span>
        <span class="badge">${escapeHtml(t('jobtypes.' + j.job_type))}</span>
        ${j.status !== 'active' ? `<span class="badge badge-${j.status}">${escapeHtml(t('status.' + j.status))}</span>` : ''}</div>
      <h3><a href="/job-details.html?id=${j.id}">${escapeHtml(j.title)}</a></h3>
      <div class="job-meta"><span>🏢 ${escapeHtml(j.company)}</span><span>📍 ${escapeHtml(j.location)}</span>
        <span>💰 ${salaryHtml(j.salary_min, j.salary_max, j.currency)}</span></div>
      ${whatsappCardLink(j)}
      <div class="actions"><span></span><span>
        <button class="btn btn-ghost btn-sm" type="button" data-action="remove" data-id="${j.id}">${escapeHtml(t('saved.remove'))}</button>
        <a class="btn btn-sm" href="/job-details.html?id=${j.id}">${escapeHtml(t('common.view'))}</a></span></div></article>`;
  const render = () => {
    grid.innerHTML = rows.length
      ? rows.map(cardHtml).join('')
      : emptyState('⭐', 'saved.empty', 'saved.emptyHint', `<a class="btn" href="/index.html">${escapeHtml(t('nav.searchJobs'))}</a>`);
  };

  const scroller = createInfiniteScroll({
    sentinel, button: moreBtn,
    loadMore: async () => {
      const res = await api.get(`/saved-jobs?page=${page + 1}&limit=20&sort=${sort}`);
      page += 1;
      rows.push(...res.data);
      render();
      return res.hasMore;
    },
  });
  const loadFirst = async () => {
    try {
      grid.innerHTML = skeletonCards(3);
      const res = await api.get(`/saved-jobs?page=1&limit=20&sort=${sort}`, { fresh: true });
      rows = res.data; page = 1; render();
      scroller.setDone(!res.hasMore);
      if (res.hasMore) scroller.reset();
    } catch (err) { grid.innerHTML = emptyState('⚠️', 'errors.generic', null); showToast(errorMessage(err), 'error'); scroller.setDone(true); }
  };
  await loadFirst();
  sortBtn.addEventListener('click', () => pickOne({
    title: t('filters.sort'), value: sort,
    options: Object.keys(sortKey).map((v) => ({ value: v, label: t(sortKey[v]) })),
    onPick: (v) => {
      sort = v; paintSort();
      const p = new URLSearchParams(location.search); v === 'newest' ? p.delete('sort') : p.set('sort', v);
      history.replaceState(null, '', location.pathname + (p.toString() ? `?${p}` : ''));
      loadFirst();
    },
  }));
  document.addEventListener('languagechange', paintSort);

  grid.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-action="remove"]');
    if (!b) return;
    const id = b.dataset.id;
    const backup = rows;
    rows = rows.filter((r) => String(r.id) !== id); // optimistic
    render();
    try { await api.del(`/jobs/${id}/save`); showToast(t('jobs.unsavedToast'), 'success', 2200); }
    catch (err) { rows = backup; render(); showToast(errorMessage(err), 'error'); }
  });
  document.addEventListener('languagechange', render);
  document.addEventListener('currencychange', render);
}

const page = document.body.dataset.page;
const ok = await initPage({ role: page === 'saved' ? 'seeker' : undefined });
if (ok) {
  if (page === 'home') await homePage();
  if (page === 'saved') await savedPage();
  applyTranslations();
}
