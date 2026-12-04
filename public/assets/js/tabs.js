// Accessible, responsive tab bar. Desktop = underline bar, tablet = scroll + fade edges, mobile = scroll + "More ▾" sheet (> 6 tabs).
import { openSheet, ensureCss } from '/assets/js/bottom-sheet.js';
import { t } from '/assets/js/i18n.js';

ensureCss('/assets/css/tabs.css');
const MOBILE = matchMedia('(max-width: 639px)');
const MOBILE_VISIBLE = 5;
const MOBILE_MAX = 6;

/**
 * initTabs(host, { tabs: [{id, label, count?}], active, onChange(id), ariaLabel })
 * Returns { setActive(id), setCount(id, n), setTabs(tabs), get active() }.
 */
export function initTabs(host, { tabs, active, onChange, ariaLabel = '' }) {
  let model = tabs.slice();
  let current = active ?? model[0]?.id;
  host.innerHTML = '';
  const bar = document.createElement('div');
  bar.className = 'tabbar';
  bar.setAttribute('role', 'tablist');
  if (ariaLabel) bar.setAttribute('aria-label', ariaLabel);
  const scroll = document.createElement('div');
  scroll.className = 'tabbar__scroll';
  bar.appendChild(scroll);
  host.appendChild(bar);

  const collapsed = () => MOBILE.matches && model.length > MOBILE_MAX;
  const visibleTabs = () => {
    if (!collapsed()) return { shown: model, hidden: [] };
    let shown = model.slice(0, MOBILE_VISIBLE);
    const hidden = model.slice(MOBILE_VISIBLE);
    if (hidden.some((x) => x.id === current)) { // keep the active tab visible
      shown = [...shown.slice(0, MOBILE_VISIBLE - 1), model.find((x) => x.id === current)];
    }
    return { shown, hidden: model.filter((x) => !shown.includes(x)) };
  };

  function render() {
    const { shown, hidden } = visibleTabs();
    scroll.replaceChildren();
    shown.forEach((tab) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'tabbar__tab' + (tab.id === current ? ' is-active' : '');
      b.id = `tab-${tab.id}`;
      b.dataset.tab = tab.id;
      b.setAttribute('role', 'tab');
      b.setAttribute('aria-selected', String(tab.id === current));
      b.tabIndex = tab.id === current ? 0 : -1;
      const label = document.createElement('span');
      label.textContent = tab.label;
      b.appendChild(label);
      if (tab.count != null) {
        const c = document.createElement('span');
        c.className = 'tabbar__count';
        c.textContent = String(tab.count);
        b.appendChild(c);
      }
      scroll.appendChild(b);
    });
    if (hidden.length) {
      const more = document.createElement('button');
      more.type = 'button';
      more.className = 'tabbar__more';
      more.setAttribute('aria-haspopup', 'dialog');
      more.textContent = `${t('tabs.more')} ▾`;
      more.addEventListener('click', openMore);
      scroll.appendChild(more);
    }
    requestAnimationFrame(() => { revealActive(false); fades(); });
  }

  function openMore() {
    const { hidden } = visibleTabs();
    const list = document.createElement('div');
    list.className = 'sheet-tab-list';
    list.setAttribute('role', 'tablist');
    hidden.forEach((tab) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'sheet-tab';
      b.setAttribute('role', 'tab');
      b.setAttribute('aria-selected', String(tab.id === current));
      b.dataset.tab = tab.id;
      b.innerHTML = '<span></span>';
      b.firstChild.textContent = tab.label;
      if (tab.count != null) { const c = document.createElement('span'); c.className = 'tabbar__count'; c.textContent = String(tab.count); b.appendChild(c); }
      list.appendChild(b);
    });
    const sheet = openSheet({ title: t('tabs.more'), content: list });
    list.addEventListener('click', (e) => {
      const b = e.target.closest('[data-tab]');
      if (!b) return;
      sheet.close();
      select(b.dataset.tab, true);
    });
  }

  function revealActive(smooth = true) {
    const el = scroll.querySelector('.is-active');
    if (!el) return;
    const left = el.offsetLeft - (scroll.clientWidth - el.offsetWidth) / 2;
    if (scroll.scrollWidth > scroll.clientWidth) scroll.scrollTo({ left: Math.max(0, left), behavior: smooth && !matchMedia('(prefers-reduced-motion: reduce)').matches ? 'smooth' : 'auto' });
  }

  function fades() {
    const max = scroll.scrollWidth - scroll.clientWidth;
    const rtl = getComputedStyle(scroll).direction === 'rtl';
    const pos = Math.abs(scroll.scrollLeft);
    const atStart = pos <= 2, atEnd = pos >= max - 2;
    bar.toggleAttribute('data-fade-start', max > 2 && !atStart && !rtl ? true : (max > 2 && !atEnd && rtl));
    bar.toggleAttribute('data-fade-end', max > 2 && !atEnd && !rtl ? true : (max > 2 && !atStart && rtl));
  }

  function select(id, user = false) {
    if (id === current && user) return;
    current = id;
    render();
    scroll.querySelector('.is-active')?.focus({ preventScroll: true });
    if (user) onChange?.(id);
  }

  scroll.addEventListener('click', (e) => { const b = e.target.closest('.tabbar__tab'); if (b) select(b.dataset.tab, true); });
  scroll.addEventListener('keydown', (e) => {
    const tabsEls = [...scroll.querySelectorAll('.tabbar__tab')];
    const i = tabsEls.indexOf(document.activeElement);
    if (i < 0) return;
    const rtl = getComputedStyle(scroll).direction === 'rtl';
    const next = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1 }[e.key];
    let target = null;
    if (next) target = tabsEls[(i + next + tabsEls.length) % tabsEls.length];
    else if (e.key === 'Home') target = tabsEls[0];
    else if (e.key === 'End') target = tabsEls[tabsEls.length - 1];
    if (target) { e.preventDefault(); select(target.dataset.tab, true); }
  });
  scroll.addEventListener('scroll', fades, { passive: true });
  window.addEventListener('resize', () => { render(); });
  MOBILE.addEventListener?.('change', render);
  document.addEventListener('languagechange', () => { /* labels are set by the caller via setTabs */ });

  render();
  return {
    get active() { return current; },
    setActive(id) { select(id, false); },
    setCount(id, n) { const m = model.find((x) => x.id === id); if (m) { m.count = n; render(); } },
    setTabs(next) { model = next.slice(); render(); },
  };
}
