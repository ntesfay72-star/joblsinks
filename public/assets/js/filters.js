// Job filters: one form, three presentations (sidebar / drawer / bottom sheet), URL-synced state, live result pre-count,
// removable chips. URL schema: ?q=dev&cat=1,2&loc=Addis&type=remote&exp=mid&sal=30000-70000&posted=7d&sort=newest&page=1
import { api } from '/assets/js/api.js';
import { $, escapeHtml, debounce, t } from '/assets/js/utils.js';
import { getCurrency, currencyList, formatAmount } from '/assets/js/i18n.js';
import { openSheet, pickOne, ensureCss } from '/assets/js/bottom-sheet.js';

ensureCss('/assets/css/filters.css');

export const JOB_TYPES = ['full-time', 'part-time', 'contract', 'internship', 'remote'];
export const LEVELS = ['entry', 'mid', 'senior', 'lead'];
const POSTED = { '24h': 1, '7d': 7, '30d': 30 };
const SORTS = ['newest', 'salary_desc', 'salary_asc', 'best_match', 'relevance'];
const SS_KEY = 'js_filters_v3';
const SALARY_USD_CAP = 10000;
const EMPTY = () => ({ q: '', cat: [], loc: '', type: [], exp: [], salMin: '', salMax: '', posted: '', sort: 'newest', page: 1 });

const csv = (s) => String(s || '').split(',').map((x) => x.trim()).filter(Boolean);

/* ---------- salary slider scale (per display currency) ---------- */
export function salaryScale(code = getCurrency()) {
  const rate = Number(currencyList().find((c) => c.code === code)?.rate) || 1;
  const raw = (SALARY_USD_CAP * rate) / 100;
  const mag = 10 ** Math.floor(Math.log10(raw));
  const f = raw / mag;
  const step = mag * (f >= 5 ? 5 : f >= 2 ? 2 : 1);
  return { step, cap: step * 100 };
}

/* ---------- URL <-> state ---------- */
export function readFilters({ useSession = false } = {}) {
  const p = new URLSearchParams(location.search);
  const s = EMPTY();
  s.q = p.get('q') || '';
  s.cat = csv(p.get('cat'));
  s.loc = p.get('loc') || '';
  s.type = csv(p.get('type')).filter((x) => JOB_TYPES.includes(x));
  s.exp = csv(p.get('exp')).filter((x) => LEVELS.includes(x));
  const m = /^(\d*)-(\d*)$/.exec(p.get('sal') || '');
  if (m) { s.salMin = m[1] ? Number(m[1]) : ''; s.salMax = m[2] ? Number(m[2]) : ''; }
  s.posted = POSTED[p.get('posted')] ? p.get('posted') : '';
  s.sort = SORTS.includes(p.get('sort')) ? p.get('sort') : 'newest';
  s.page = Math.max(1, parseInt(p.get('page') || '1', 10) || 1);
  const empty = !p.toString();
  if (useSession && empty) {
    try { const saved = JSON.parse(sessionStorage.getItem(SS_KEY) || 'null'); if (saved) Object.assign(s, EMPTY(), saved, { page: 1 }); } catch { /* ignore */ }
  }
  return s;
}

function urlFor(s) {
  const p = new URLSearchParams();
  if (s.q) p.set('q', s.q);
  if (s.cat.length) p.set('cat', s.cat.join(','));
  if (s.loc) p.set('loc', s.loc);
  if (s.type.length) p.set('type', s.type.join(','));
  if (s.exp.length) p.set('exp', s.exp.join(','));
  if (s.salMin !== '' || s.salMax !== '') p.set('sal', `${s.salMin}-${s.salMax}`);
  if (s.posted) p.set('posted', s.posted);
  if (s.sort !== 'newest') p.set('sort', s.sort);
  if (s.page > 1) p.set('page', String(s.page));
  const qs = p.toString();
  return location.pathname + (qs ? `?${qs}` : '');
}

/** push = new history entry (a filter changed); otherwise replace (page number while scrolling). */
export function writeFilters(s, { push = false } = {}) {
  const url = urlFor(s);
  if (url !== location.pathname + location.search) history[push ? 'pushState' : 'replaceState'](null, '', url);
  try { sessionStorage.setItem(SS_KEY, JSON.stringify({ ...s, page: 1 })); } catch { /* ignore */ }
}

/** API query string. Salary values are in the viewer's currency, which the server converts per job. */
export function toQuery(s, limit = 10, page = s.page) {
  const p = new URLSearchParams();
  if (s.q) p.set('q', s.q);
  if (s.cat.length) p.set('category', s.cat.join(','));
  if (s.loc) p.set('location', s.loc);
  if (s.type.length) p.set('type', s.type.join(','));
  if (s.exp.length) p.set('experience', s.exp.join(','));
  if (s.salMin !== '') p.set('min_salary', String(s.salMin));
  if (s.salMax !== '') p.set('max_salary', String(s.salMax));
  if (s.salMin !== '' || s.salMax !== '') p.set('currency', getCurrency());
  if (s.posted) p.set('days', String(POSTED[s.posted]));
  if (s.sort !== 'newest') p.set('sort', s.sort);
  p.set('page', String(page));
  p.set('limit', String(limit));
  return p.toString();
}

const sameState = (a, b) => urlFor({ ...a, page: 1 }) === urlFor({ ...b, page: 1 });

export const activeCount = (s) => s.cat.length + s.type.length + s.exp.length + (s.loc ? 1 : 0) + (s.q ? 1 : 0)
  + (s.salMin !== '' || s.salMax !== '' ? 1 : 0) + (s.posted ? 1 : 0);

const sortLabel = (v) => t({ newest: 'filters.sortNewest', salary_desc: 'filters.sortSalaryDesc', salary_asc: 'filters.sortSalaryAsc', best_match: 'filters.sortBest', relevance: 'filters.sortRelevance' }[v]);
const modeNow = () => (matchMedia('(min-width: 1025px)').matches ? 'desktop' : matchMedia('(min-width: 640px)').matches ? 'tablet' : 'mobile');

/**
 * initFilters(onChange) — expects #filters (aside), #filters-toolbar and #filter-chips in the page.
 * onChange(state) fires when the *committed* filters change. Returns { state, setPageInUrl }.
 */
export async function initFilters(onChange) {
  const aside = $('#filters');
  const toolbar = $('#filters-toolbar');
  const chipsEl = $('#filter-chips');
  let categories = [];
  try { categories = (await api.get('/categories')).data; } catch { /* filters still work without */ }

  let state = readFilters({ useSession: true });
  let draft = null;             // edits inside the sheet/drawer, committed on Apply
  let sheet = null;
  let mode = modeNow();
  let scale = salaryScale();

  const form = document.createElement('form');
  form.className = 'filters__form';
  form.id = 'filter-form';
  form.setAttribute('novalidate', '');
  form.addEventListener('submit', (e) => e.preventDefault());
  aside.appendChild(form);

  /* ---------- form rendering ---------- */
  const group = (id, titleKey, body, extra = '') => `<details class="fgroup fg--${id}" data-group="${id}" open ${extra}>
    <summary><span>${escapeHtml(t(titleKey))}</span><span class="fgroup__badge" hidden></span></summary><div class="fgroup__body">${body}</div></details>`;
  const opt = (name, value, label, checked) => `<label class="opt"><input type="checkbox" name="${name}" value="${escapeHtml(value)}" ${checked ? 'checked' : ''}><span>${label}</span></label>`;
  const radio = (name, value, label, checked) => `<label class="opt"><input type="radio" name="${name}" value="${escapeHtml(value)}" ${checked ? 'checked' : ''}><span>${escapeHtml(label)}</span></label>`;

  function renderForm(s) {
    scale = salaryScale();
    const cur = getCurrency();
    const lo = s.salMin === '' ? 0 : Math.min(s.salMin, scale.cap), hi = s.salMax === '' ? scale.cap : Math.min(s.salMax, scale.cap);
    form.innerHTML =
      group('search', 'filters.keyword', `<input type="search" name="q" list="suggest-list" value="${escapeHtml(s.q)}" placeholder="${escapeHtml(t('filters.keywordPlaceholder'))}" autocomplete="off" aria-label="${escapeHtml(t('filters.keyword'))}">`) +
      group('cat', 'filters.category', `<div class="fgroup__scroll">${categories.map((c) => opt('cat', String(c.id), `${escapeHtml(c.icon)} ${escapeHtml(c.name)}`, s.cat.includes(String(c.id)))).join('')}</div>`) +
      group('loc', 'filters.location', `<input type="text" name="loc" value="${escapeHtml(s.loc)}" placeholder="${escapeHtml(t('filters.locationPlaceholder'))}" autocomplete="off" aria-label="${escapeHtml(t('filters.location'))}">`) +
      group('type', 'filters.type', JOB_TYPES.map((x) => opt('type', x, escapeHtml(t('jobtypes.' + x)), s.type.includes(x))).join('')) +
      group('exp', 'filters.experience', LEVELS.map((x) => opt('exp', x, escapeHtml(t('levels.' + x)), s.exp.includes(x))).join('')) +
      group('sal', 'filters.salary', `<div class="salary-label" aria-live="polite" data-salary-label></div>
        <div class="dual-range" data-cap="${scale.cap}">
          <div class="dual-range__track"></div><div class="dual-range__fill"></div>
          <input type="range" name="salMin" min="0" max="${scale.cap}" step="${scale.step}" value="${lo}" aria-label="${escapeHtml(t('filters.minSalary'))} (${cur})">
          <input type="range" name="salMax" min="0" max="${scale.cap}" step="${scale.step}" value="${hi}" aria-label="${escapeHtml(t('filters.maxSalary'))} (${cur})">
        </div>`) +
      group('posted', 'filters.posted', [['', 'filters.anyTime'], ['24h', 'filters.last24h'], ['7d', 'filters.last7d'], ['30d', 'filters.last30d']].map(([v, k]) => radio('posted', v, t(k), s.posted === v)).join('')) +
      group('sort', 'filters.sort', `<select name="sort" aria-label="${escapeHtml(t('filters.sort'))}">${SORTS.map((v) => `<option value="${v}" ${s.sort === v ? 'selected' : ''}>${escapeHtml(sortLabel(v))}</option>`).join('')}</select>`) +
      `<button class="btn btn-ghost btn-block filters__clear" type="button" data-clear>${escapeHtml(t('filters.clearAll'))}</button>`;
    paintDerived();
  }

  const checked = (name) => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((i) => i.value);
  function readForm(base) {
    const s = { ...base };
    const q = form.querySelector('[name="q"]');
    if (mode === 'desktop' && q) s.q = q.value.trim();
    s.cat = checked('cat');
    s.loc = form.querySelector('[name="loc"]').value.trim();
    s.type = checked('type');
    s.exp = checked('exp');
    let lo = Number(form.querySelector('[name="salMin"]').value), hi = Number(form.querySelector('[name="salMax"]').value);
    if (lo > hi) { // keep the handles from crossing
      if (document.activeElement?.name === 'salMin') { hi = lo; form.querySelector('[name="salMax"]').value = String(hi); } else { lo = hi; form.querySelector('[name="salMin"]').value = String(lo); }
    }
    s.salMin = lo > 0 ? lo : '';
    s.salMax = hi < scale.cap ? hi : '';
    s.posted = form.querySelector('input[name="posted"]:checked')?.value || '';
    if (mode === 'desktop') s.sort = form.querySelector('[name="sort"]').value;
    s.page = 1;
    return s;
  }

  /** Badges on group headers + salary label + slider fill, from the form's current values. */
  function paintDerived() {
    const cur = getCurrency();
    const lo = Number(form.querySelector('[name="salMin"]').value), hi = Number(form.querySelector('[name="salMax"]').value);
    const a = Math.min(lo, hi), b = Math.max(lo, hi);
    form.querySelector('[data-salary-label]').textContent = `${formatAmount(a, cur, { decimals: 0 })} – ${b >= scale.cap ? t('filters.noLimit') : formatAmount(b, cur, { decimals: 0 })}`;
    const fill = form.querySelector('.dual-range__fill');
    fill.style.insetInlineStart = `${(a / scale.cap) * 100}%`;
    fill.style.width = `${((b - a) / scale.cap) * 100}%`;
    const counts = {
      cat: checked('cat').length, type: checked('type').length, exp: checked('exp').length,
      loc: form.querySelector('[name="loc"]').value.trim() ? 1 : 0, sal: a > 0 || b < scale.cap ? 1 : 0, posted: form.querySelector('input[name="posted"]:checked')?.value ? 1 : 0,
    };
    for (const [g, n] of Object.entries(counts)) {
      const badge = form.querySelector(`[data-group="${g}"] .fgroup__badge`);
      if (badge) { badge.textContent = String(n); badge.hidden = !n; }
    }
  }

  /* ---------- toolbar (tablet + mobile) ---------- */
  function renderToolbar() {
    toolbar.innerHTML = `<div class="filters__row"><input type="search" list="suggest-list" value="${escapeHtml(state.q)}" placeholder="${escapeHtml(t('filters.keywordPlaceholder'))}" aria-label="${escapeHtml(t('filters.keyword'))}" autocomplete="off" enterkeyhint="search"></div>
      <div class="filters__row"><button type="button" class="filters__trigger" data-count="${activeCount({ ...state, q: '' })}" aria-haspopup="dialog">${escapeHtml(t('filters.button'))}</button>
      <button type="button" class="filters__sort" aria-haspopup="dialog">${escapeHtml(t('filters.sort'))}: ${escapeHtml(sortLabel(state.sort))}</button></div>`;
    toolbar.toggleAttribute('data-active', mode !== 'desktop');
  }

  /* ---------- chips ---------- */
  function renderChips() {
    const items = [];
    const catName = (id) => categories.find((c) => String(c.id) === String(id))?.name || id;
    if (state.q) items.push(['q', '', `“${state.q}”`]);
    state.cat.forEach((id) => items.push(['cat', id, catName(id)]));
    if (state.loc) items.push(['loc', '', `📍 ${state.loc}`]);
    state.type.forEach((x) => items.push(['type', x, t('jobtypes.' + x)]));
    state.exp.forEach((x) => items.push(['exp', x, t('levels.' + x)]));
    if (state.salMin !== '' || state.salMax !== '') {
      const cur = getCurrency();
      items.push(['sal', '', `${state.salMin === '' ? 0 : formatAmount(state.salMin, cur, { decimals: 0 })} – ${state.salMax === '' ? t('filters.noLimit') : formatAmount(state.salMax, cur, { decimals: 0 })}`]);
    }
    if (state.posted) items.push(['posted', '', t({ '24h': 'filters.last24h', '7d': 'filters.last7d', '30d': 'filters.last30d' }[state.posted])]);
    chipsEl.setAttribute('aria-label', t('filters.activeFilters'));
    chipsEl.innerHTML = items.map(([k, v, label]) => `<span class="chip">${escapeHtml(label)}<button type="button" data-k="${k}" data-v="${escapeHtml(v)}" aria-label="${escapeHtml(t('filters.removeFilter', { name: label }))}">×</button></span>`).join('')
      + (items.length >= 2 ? `<button type="button" class="chip chip--clear" data-all>${escapeHtml(t('filters.clearAll'))}</button>` : '');
  }

  /* ---------- commit ---------- */
  function commit(next, { push = true } = {}) {
    state = { ...next, page: 1 };
    writeFilters(state, { push });
    if (mode === 'desktop') syncForm();
    renderToolbar();
    renderChips();
    onChange({ ...state });
  }
  const syncForm = () => { if (!form.contains(document.activeElement)) renderForm(state); else paintDerived(); };

  chipsEl.addEventListener('click', (e) => {
    if (e.target.closest('[data-all]')) { commit({ ...EMPTY(), sort: state.sort }); renderForm(state); return; }
    const b = e.target.closest('button[data-k]');
    if (!b) return;
    const { k, v } = b.dataset;
    const n = { ...state };
    if (['cat', 'type', 'exp'].includes(k)) n[k] = n[k].filter((x) => x !== v);
    else if (k === 'sal') { n.salMin = ''; n.salMax = ''; } else n[k] = '';
    commit(n);
    renderForm(state);
  });

  /* ---------- form events ---------- */
  const liveCommit = debounce(() => commit(readForm(state)), 300);
  const liveText = debounce(() => commit(readForm(state)), 450);
  const precount = debounce(updatePrecount, 250);

  form.addEventListener('input', (e) => {
    paintDerived();
    if (sheet) { draft = readForm(draft); precount(); return; }
    if (e.target.matches('[name="q"], [name="loc"]')) liveText(); else liveCommit();
  });
  form.addEventListener('change', (e) => {
    if (e.target.matches('[name="q"], [name="loc"], [type="range"]')) return;
    paintDerived();
    if (sheet) { draft = readForm(draft); precount(); } else { liveText.cancel(); liveCommit(); }
  });
  form.addEventListener('click', (e) => {
    if (e.target.closest('[data-clear]')) { commit({ ...EMPTY(), sort: state.sort }); renderForm(state); }
  });
  // mobile: accordion — opening a group closes the others
  form.addEventListener('toggle', (e) => {
    if (mode !== 'mobile' || !e.target.open) return;
    form.querySelectorAll('details.fgroup[open]').forEach((d) => { if (d !== e.target) d.open = false; });
  }, true);

  toolbar.addEventListener('input', debounce((e) => {
    if (!e.target.matches('input[type="search"]')) return;
    commit({ ...state, q: e.target.value.trim() });
  }, 450));
  toolbar.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input[type="search"]')) { e.preventDefault(); commit({ ...state, q: e.target.value.trim() }); } });
  toolbar.addEventListener('click', (e) => {
    if (e.target.closest('.filters__trigger')) openFilters();
    if (e.target.closest('.filters__sort')) {
      pickOne({
        title: t('filters.sort'), value: state.sort,
        options: SORTS.map((v) => ({ value: v, label: sortLabel(v) })),
        onPick: (v) => commit({ ...state, sort: v }),
      });
    }
  });

  /* ---------- drawer / sheet ---------- */
  async function updatePrecount() {
    if (!sheet) return;
    const btn = sheet.footer.querySelector('[data-apply]');
    try {
      const res = await api.get('/jobs/count?' + toQuery(draft, 1, 1).replace(/&?(page|limit)=\d+/g, ''), { noRedirect: true, fresh: true });
      if (sheet) btn.textContent = mode === 'mobile' ? t('filters.showResults', { n: res.count }) : `${t('filters.apply')} (${res.count})`;
    } catch { if (sheet) btn.textContent = t('filters.apply'); }
  }

  function openFilters() {
    draft = { ...state, cat: [...state.cat], type: [...state.type], exp: [...state.exp] };
    const footer = document.createElement('div');
    footer.style.display = 'contents';
    footer.innerHTML = `<button type="button" class="btn btn-ghost" data-reset>${escapeHtml(t('filters.clear'))}</button>
      <button type="button" class="btn btn-primary-grow" data-apply>${escapeHtml(mode === 'mobile' ? t('filters.showResults', { n: '…' }) : t('filters.apply'))}</button>`;
    sheet = openSheet({
      title: t('filters.title'), variant: mode === 'mobile' ? 'sheet' : 'drawer', content: form, footer,
      onClose: () => { // closing by any route other than Apply discards the draft
        sheet = null; draft = null;
        aside.appendChild(form);
        renderForm(state);
        toolbar.querySelector('.filters__trigger')?.focus?.();
      },
    });
    renderForm(draft);
    if (mode === 'mobile') form.querySelectorAll('details.fgroup').forEach((d, i) => { d.open = d.dataset.group === 'cat'; });
    sheet.footer.addEventListener('click', (e) => {
      if (e.target.closest('[data-reset]')) {
        draft = { ...EMPTY(), q: state.q, sort: state.sort };
        renderForm(draft);
        precount();
      }
      if (e.target.closest('[data-apply]')) {
        const next = { ...draft };
        const s = sheet; sheet = null; // so onClose doesn't discard
        s.close();
        commit(next);
      }
    });
    updatePrecount();
  }

  /* ---------- search suggestions ---------- */
  let dl = document.getElementById('suggest-list');
  if (!dl) { dl = document.createElement('datalist'); dl.id = 'suggest-list'; document.body.appendChild(dl); }
  let sugSeq = 0;
  document.addEventListener('input', debounce(async (e) => {
    if (!e.target.matches('input[list="suggest-list"]')) return;
    const q = e.target.value.trim();
    if (q.length < 2) { dl.innerHTML = ''; return; }
    const mine = ++sugSeq;
    try {
      const res = await api.get('/search/suggest?q=' + encodeURIComponent(q), { noRedirect: true });
      if (mine !== sugSeq) return;
      dl.innerHTML = res.data.map((s) => `<option value="${escapeHtml(s.text)}">${s.type === 'company' ? '🏢' : '💼'}</option>`).join('');
    } catch { /* suggestions are optional */ }
  }, 250));

  /* ---------- responsive mode, header offset, language/currency ---------- */
  const setHeaderH = () => document.documentElement.style.setProperty('--header-h', `${document.getElementById('site-header')?.offsetHeight || 64}px`);
  setHeaderH();
  window.addEventListener('resize', debounce(setHeaderH, 150));
  const onMode = () => {
    const next = modeNow();
    if (next === mode) return;
    sheet?.close();
    mode = next;
    aside.dataset.mode = mode;
    renderToolbar();
    renderForm(state);
  };
  matchMedia('(min-width: 1025px)').addEventListener?.('change', onMode);
  matchMedia('(min-width: 640px)').addEventListener?.('change', onMode);

  document.addEventListener('languagechange', () => { sheet?.close(); renderForm(state); renderToolbar(); renderChips(); });
  document.addEventListener('currencychange', (e) => {
    // convert the stored salary range into the new currency so the filter keeps meaning the same thing
    const prev = scale; const next = salaryScale();
    const conv = (v) => (v === '' ? '' : Math.round(v / (prev.cap / next.cap) / next.step) * next.step);
    if (state.salMin !== '' || state.salMax !== '') { state = { ...state, salMin: conv(state.salMin), salMax: conv(state.salMax) }; writeFilters(state); onChange({ ...state }); }
    scale = next; renderForm(state); renderChips();
  });
  window.addEventListener('popstate', () => {
    sheet?.close();
    state = readFilters();
    renderForm(state); renderToolbar(); renderChips();
    onChange({ ...state });
  });

  aside.dataset.mode = mode;
  renderForm(state);
  renderToolbar();
  renderChips();
  writeFilters(state); // reflect restored session filters in the URL

  return {
    get state() { return state; },
    setPageInUrl(p) { state.page = p; writeFilters(state); },
  };
}
