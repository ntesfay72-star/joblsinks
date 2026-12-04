// i18n: initI18n(), t(key), setLanguage(lang) + locale-aware currency (USD default, ETB option).
import { api } from '/assets/js/api.js';

const SUPPORTED = { en: 'English', am: 'አማርኛ', ti: 'ትግርኛ' };
const INTL_LOCALE = { en: 'en-US', am: 'am-ET', ti: 'ti-ET' };
const LS_KEY = 'js_lang';
const LS_CUR = 'js_currency';
let current = 'en';
let dict = {};
let fallback = {};
let currency = 'USD';       // the viewer's preferred display currency
let currencies = [];        // active currencies from GET /api/currencies: {code, name, symbol, decimal_places, rate (per 1 USD), is_default}
let defaultCurrency = 'USD';

const get = (obj, path) => path.split('.').reduce((o, k) => (o == null ? o : o[k]), obj);

export function t(key, vars = {}) {
  let s = get(dict, key);
  if (s == null) s = get(fallback, key);
  if (s == null) return key;
  return String(s).replace(/\{(\w+)\}/g, (_, k) => (vars[k] ?? `{${k}}`));
}

export const getLanguage = () => current;
export const getCurrency = () => currency;
export const getDefaultCurrency = () => defaultCurrency;
export const currencyList = () => currencies;
const info = (code) => currencies.find((c) => c.code === code);
const intlLocale = () => (Intl.NumberFormat.supportedLocalesOf([INTL_LOCALE[current]]).length ? INTL_LOCALE[current] : 'en-US');

/** rate = units of the currency per 1 USD. Returns null when either currency is unknown. */
export function convert(amount, from, to) {
  if (from === to) return Number(amount);
  const a = info(from), b = info(to);
  if (!a || !b || !Number(a.rate)) return null;
  return (Number(amount) / Number(a.rate)) * Number(b.rate);
}

/** Format an amount that is already in `code` (e.g. 40000, "ETB" -> "ETB 40,000" in the viewer's locale). */
export function formatAmount(amount, code = 'USD', { decimals } = {}) {
  const d = decimals ?? info(code)?.decimal_places ?? 2;
  const opts = { style: 'currency', currency: code, currencyDisplay: 'code', minimumFractionDigits: 0, maximumFractionDigits: Math.min(d, 2) };
  try { return new Intl.NumberFormat(intlLocale(), opts).format(Number(amount)).replace(/\u00a0/g, ' '); }
  catch { return `${Number(amount).toLocaleString('en-US', { maximumFractionDigits: d })} ${code}`; }
}

/** Format `amount` (in `from`) in the viewer's preferred currency, converting when needed. */
export function formatMoney(amount, from = 'USD') {
  const v = convert(amount, from, currency);
  return v == null ? formatAmount(amount, from) : formatAmount(v, currency);
}

export function setCurrency(code, { persist = true } = {}) {
  if (!info(code)) return;
  currency = code;
  try { localStorage.setItem(LS_CUR, code); } catch { /* ignore */ }
  const sel = document.getElementById('currency-select');
  if (sel) sel.value = code;
  if (persist && localStorage.getItem('js_token')) api.put('/profile/preferred-currency', { currency: code }, { noRedirect: true, keepCache: true }).catch(() => {});
  document.dispatchEvent(new CustomEvent('currencychange', { detail: { currency: code } }));
}

async function load(lang) {
  const res = await fetch(`/assets/locales/${lang}.json`, { cache: 'no-cache' });
  if (!res.ok) throw new Error('locale load failed');
  return res.json();
}

function detect() {
  let saved = null;
  try { saved = localStorage.getItem(LS_KEY); } catch { /* ignore */ }
  if (saved && SUPPORTED[saved]) return saved;
  const nav = (navigator.language || 'en').toLowerCase().slice(0, 2);
  return SUPPORTED[nav] ? nav : 'en';
}

export function applyTranslations(root = document) {
  root.querySelectorAll('[data-i18n]').forEach((el) => { el.textContent = t(el.dataset.i18n); });
  root.querySelectorAll('[data-i18n-placeholder]').forEach((el) => { el.placeholder = t(el.dataset.i18nPlaceholder); });
  root.querySelectorAll('[data-i18n-aria-label]').forEach((el) => { el.setAttribute('aria-label', t(el.dataset.i18nAriaLabel)); });
  root.querySelectorAll('[data-i18n-title]').forEach((el) => { el.title = t(el.dataset.i18nTitle); });
  const titleKey = document.body?.dataset.titleKey;
  if (titleKey) document.title = `${t(titleKey)} · ${t('brand')}`;
  document.documentElement.lang = current;
  document.documentElement.dir = 'auto'; // RTL-safe: direction follows the text
}

export async function setLanguage(lang) {
  if (!SUPPORTED[lang]) lang = 'en';
  dict = await load(lang);
  current = lang;
  try { localStorage.setItem(LS_KEY, lang); } catch { /* ignore */ }
  applyTranslations();
  const sel = document.getElementById('lang-select');
  if (sel) sel.value = lang;
  document.dispatchEvent(new CustomEvent('languagechange', { detail: { lang } }));
}

/** Emails are sent in the user's language: tell the server when a signed-in user switches. */
export function persistLocale(lang) {
  try { if (localStorage.getItem('js_token')) api.put('/profile/locale', { locale: lang }, { noRedirect: true, keepCache: true }).catch(() => {}); } catch { /* ignore */ }
}

function injectSwitchers() {
  const host = document.querySelector('.header-tools') || document.querySelector('header') || document.body;
  if (!document.getElementById('currency-select')) {
    const cur = document.createElement('select');
    cur.id = 'currency-select';
    cur.className = 'lang-select';
    cur.setAttribute('data-i18n-aria-label', 'a11y.currency');
    cur.innerHTML = '<option value="USD">USD</option>';
    cur.addEventListener('change', () => setCurrency(cur.value));
    host.prepend(cur);
  }
  if (!document.getElementById('lang-select')) {
    const sel = document.createElement('select');
    sel.id = 'lang-select';
    sel.className = 'lang-select';
    sel.setAttribute('data-i18n-aria-label', 'a11y.language');
    for (const [code, label] of Object.entries(SUPPORTED)) {
      const o = document.createElement('option');
      o.value = code;
      o.textContent = label;
      sel.appendChild(o);
    }
    sel.addEventListener('change', () => setLanguage(sel.value).then(() => persistLocale(sel.value)));
    host.prepend(sel);
  }
}

function fillCurrencySelect() {
  const sel = document.getElementById('currency-select');
  if (!sel || !currencies.length) return;
  sel.innerHTML = currencies.map((c) => `<option value="${c.code}">${c.code}</option>`).join('');
  sel.value = currency;
}

/** Active currencies + site defaults come from the API; precedence: saved account choice > this browser's choice > site default. */
async function initCurrency() {
  let saved = null;
  try { saved = localStorage.getItem(LS_CUR); } catch { /* ignore */ }
  let account = null;
  try { account = JSON.parse(localStorage.getItem('js_user') || 'null')?.preferred_currency || null; } catch { /* ignore */ }
  try {
    const [list, s] = await Promise.all([api.get('/currencies', { noRedirect: true }), api.get('/settings/public', { noRedirect: true })]);
    currencies = list.data || [];
    defaultCurrency = list.default || s.default_currency || 'USD';
    window.__siteName = s.site_name;
    window.__publicSettings = s;
  } catch { currencies = [{ code: 'USD', symbol: '$', decimal_places: 2, rate: 1, is_default: true }]; }
  const ok = (c) => c && currencies.some((x) => x.code === c);
  currency = [account, saved, defaultCurrency].find(ok) || 'USD';
  fillCurrencySelect();
}

export async function initI18n() {
  try { fallback = await load('en'); } catch { fallback = {}; }
  injectSwitchers();
  await initCurrency();
  const lang = detect();
  try {
    await setLanguage(lang);
  } catch {
    dict = fallback;
    current = 'en';
    applyTranslations();
  }
}
