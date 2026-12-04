// Reusable bottom sheet / drawer: focus trap, Escape, backdrop click, body scroll lock, focus return,
// drag-to-close (closes past 30% of the sheet height or a flick faster than 0.5px/ms, otherwise snaps back).
import { t } from '/assets/js/i18n.js';

/** Pages don't need to remember the <link>: the component loads its own stylesheet once. */
export function ensureCss(href) {
  if (!document.querySelector(`link[href="${href}"]`)) {
    const l = document.createElement('link');
    l.rel = 'stylesheet';
    l.href = href;
    document.head.appendChild(l);
  }
}
ensureCss('/assets/css/bottom-sheet.css');
ensureCss('/assets/css/tabs.css'); // .sheet-radios / .sheet-tab live here

const OPEN_MS = 250;
const CLOSE_RATIO = 0.3;
const CLOSE_VELOCITY = 0.5; // px per ms
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
let uid = 0;
let locks = 0;

function lockScroll() {
  if (locks++ === 0) {
    const sbw = window.innerWidth - document.documentElement.clientWidth;
    if (sbw > 0) document.body.style.paddingInlineEnd = `${sbw}px`;
    document.body.classList.add('has-sheet');
  }
}
function unlockScroll() {
  if (--locks <= 0) {
    locks = 0;
    document.body.classList.remove('has-sheet');
    document.body.style.paddingInlineEnd = '';
  }
}

/**
 * openSheet({ title, content, footer, variant, onClose, labelledBy })
 *  content / footer: HTMLElement | string (HTML). Returns { el, body, footer, close, setTitle }.
 *  variant: 'sheet' (bottom, default) | 'drawer' (off-canvas side panel)
 */
export function openSheet({ title = '', content = '', footer = '', variant = 'sheet', onClose, className = '' } = {}) {
  const prevFocus = document.activeElement;
  const id = `sheet-title-${++uid}`;
  const root = document.createElement('div');
  root.className = `bottom-sheet ${className}`.trim();
  root.dataset.variant = variant;
  root.setAttribute('role', 'dialog');
  root.setAttribute('aria-modal', 'true');
  root.setAttribute('aria-labelledby', id);
  root.innerHTML = `<div class="bottom-sheet__backdrop"></div>
    <div class="bottom-sheet__panel">
      <div class="bottom-sheet__grab"><span class="bottom-sheet__handle"></span></div>
      <header class="bottom-sheet__header"><h2 id="${id}"></h2>
        <button class="bottom-sheet__close" type="button"></button></header>
      <div class="bottom-sheet__body"></div>
      <footer class="bottom-sheet__footer"></footer>
    </div>`;
  const panel = root.querySelector('.bottom-sheet__panel');
  const body = root.querySelector('.bottom-sheet__body');
  const foot = root.querySelector('.bottom-sheet__footer');
  const heading = root.querySelector('h2');
  const closeBtn = root.querySelector('.bottom-sheet__close');
  heading.textContent = title;
  closeBtn.textContent = '×';
  closeBtn.setAttribute('aria-label', t('common.close'));
  const put = (host, v) => { if (typeof v === 'string') host.innerHTML = v; else if (v) host.replaceChildren(v); };
  put(body, content);
  put(foot, footer);
  document.body.appendChild(root);
  lockScroll();
  requestAnimationFrame(() => requestAnimationFrame(() => root.classList.add('is-open')));

  let closed = false;
  const close = (reason = 'api') => {
    if (closed) return;
    closed = true;
    document.removeEventListener('keydown', onKey, true);
    root.classList.remove('is-open', 'is-dragging');
    panel.style.transform = '';
    const done = () => {
      root.remove();
      unlockScroll();
      if (prevFocus && document.contains(prevFocus)) prevFocus.focus?.();
      onClose?.(reason);
    };
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) done(); else setTimeout(done, 200);
  };

  function onKey(e) {
    if (e.key === 'Escape') { e.stopPropagation(); close('escape'); return; }
    if (e.key !== 'Tab') return;
    const f = [...root.querySelectorAll(FOCUSABLE)].filter((x) => x.offsetParent !== null);
    if (!f.length) { e.preventDefault(); return; }
    const first = f[0], last = f[f.length - 1];
    if (!root.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
    else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  }
  document.addEventListener('keydown', onKey, true);
  root.querySelector('.bottom-sheet__backdrop').addEventListener('click', () => close('backdrop'));
  closeBtn.addEventListener('click', () => close('button'));

  /* ---- drag to close (sheet variant): grab handle or header ---- */
  if (variant === 'sheet') {
    let startY = 0, lastY = 0, lastT = 0, vel = 0, dragging = false, h = 1, pid = null;
    const onDown = (e) => {
      if (e.target.closest('.bottom-sheet__close')) return;
      dragging = true; pid = e.pointerId;
      startY = lastY = e.clientY; lastT = e.timeStamp; vel = 0;
      h = panel.getBoundingClientRect().height || 1;
      root.classList.add('is-dragging');
      e.currentTarget.setPointerCapture?.(pid);
    };
    const onMove = (e) => {
      if (!dragging) return;
      const dy = Math.max(0, e.clientY - startY);
      const dt = Math.max(1, e.timeStamp - lastT);
      vel = (e.clientY - lastY) / dt; // positive = moving down
      lastY = e.clientY; lastT = e.timeStamp;
      panel.style.transform = `translateY(${dy}px)`;
      root.querySelector('.bottom-sheet__backdrop').style.opacity = String(Math.max(0, 1 - dy / h));
    };
    const onUp = (e) => {
      if (!dragging) return;
      dragging = false;
      e.currentTarget.releasePointerCapture?.(pid);
      const dy = Math.max(0, e.clientY - startY);
      root.classList.remove('is-dragging');
      root.querySelector('.bottom-sheet__backdrop').style.opacity = '';
      if (dy > h * CLOSE_RATIO || vel > CLOSE_VELOCITY) close('drag');
      else panel.style.transform = ''; // snap back (CSS transition animates it)
    };
    for (const h2 of [root.querySelector('.bottom-sheet__grab'), root.querySelector('.bottom-sheet__header')]) {
      h2.addEventListener('pointerdown', onDown);
      h2.addEventListener('pointermove', onMove);
      h2.addEventListener('pointerup', onUp);
      h2.addEventListener('pointercancel', onUp);
    }
  }

  setTimeout(() => {
    const target = root.querySelector('[autofocus]') || root.querySelector(`.bottom-sheet__body ${FOCUSABLE.split(', ').join(', .bottom-sheet__body ')}`) || closeBtn;
    target.focus({ preventScroll: true });
  }, OPEN_MS * 0.4);

  return { el: root, body, footer: foot, close: () => close('api'), setTitle: (s) => { heading.textContent = s; } };
}

/** Radio-list sheet: pickOne({title, options:[{value,label}], value}) -> Promise<string|null> */
export function pickOne({ title, options, value, onPick }) {
  const list = document.createElement('div');
  list.className = 'sheet-radios';
  list.setAttribute('role', 'radiogroup');
  list.innerHTML = options.map((o, i) => `<label class="sheet-radio"><input type="radio" name="sheet-pick" value="${String(o.value).replace(/"/g, '&quot;')}" ${o.value === value ? 'checked' : ''} ${i === 0 && !value ? 'autofocus' : ''}>
    <span></span></label>`).join('');
  [...list.querySelectorAll('span')].forEach((s, i) => { s.textContent = options[i].label; });
  const sheet = openSheet({ title, content: list });
  list.addEventListener('change', (e) => { onPick?.(e.target.value); sheet.close(); });
  return sheet;
}
