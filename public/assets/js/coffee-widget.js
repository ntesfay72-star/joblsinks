import { api } from '/assets/js/api.js';
import { t, applyTranslations, formatAmount } from '/assets/js/i18n.js';
import { openSheet } from '/assets/js/bottom-sheet.js';

const escapeHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

const PRESETS = [3, 5, 10, 25];
let amount = 5;

export function initCoffeeWidget() {
  if (document.querySelector('.coffee-fab')) return;
  const fab = document.createElement('button');
  fab.type = 'button';
  fab.className = 'coffee-fab';
  fab.textContent = '☕';
  fab.setAttribute('data-i18n-aria-label', 'coffee.tooltip');
  fab.setAttribute('data-i18n-title', 'coffee.tooltip');
  fab.addEventListener('click', () => openDialog(fab));
  document.body.appendChild(fab);
  applyTranslations(document.body);
}

function openDialog(trigger) {
  const settings = window.__publicSettings || {};
  const cur = String(settings.donation_currency || 'USD');
  const presets = (Array.isArray(settings.donation_amounts) && settings.donation_amounts.length ? settings.donation_amounts : PRESETS).map(Number);
  if (!presets.includes(amount)) amount = presets[Math.min(1, presets.length - 1)];
  const fmt = (n) => formatAmount(n, cur, { decimals: 0 });

  const content = document.createElement('div');
  content.className = 'coffee-body';
  content.innerHTML = `
      <div class="big" aria-hidden="true">☕</div>
      <p class="muted" data-i18n="coffee.subtitle"></p>
      <div class="coffee-amounts" role="group" data-i18n-aria-label="coffee.amountGroup">
        ${presets.map((a) => `<button type="button" class="coffee-amount" data-amount="${a}" aria-pressed="${a === amount}">${fmt(a)}</button>`).join('')}
      </div>
      <div class="coffee-custom">
        <label for="coffee-custom">${escapeHtml(t('coffee.custom'))} (${escapeHtml(cur)})</label>
        <input id="coffee-custom" type="number" min="1" step="1" inputmode="numeric" data-i18n-placeholder="coffee.customPlaceholder">
      </div>
      <div class="coffee-error" role="alert"></div>`;
  const footer = document.createElement('div');
  footer.style.display = 'contents';
  footer.innerHTML = '<button type="button" class="coffee-pay" data-i18n="coffee.pay"></button>';
  const sheet = openSheet({ title: t('coffee.title'), content, footer, className: 'coffee-sheet', onClose: () => trigger.focus() });
  applyTranslations(sheet.el);

  const custom = content.querySelector('#coffee-custom');
  const err = content.querySelector('.coffee-error');
  const pay = footer.querySelector('.coffee-pay');

  content.addEventListener('click', (e) => {
    const b = e.target.closest('.coffee-amount');
    if (!b) return;
    amount = Number(b.dataset.amount);
    custom.value = '';
    err.textContent = '';
    content.querySelectorAll('.coffee-amount').forEach((x) => x.setAttribute('aria-pressed', String(x === b)));
  });
  custom.addEventListener('input', () => {
    err.textContent = '';
    if (custom.value !== '') {
      amount = Number(custom.value);
      content.querySelectorAll('.coffee-amount').forEach((x) => x.setAttribute('aria-pressed', 'false'));
    }
  });

  pay.addEventListener('click', async () => {
    if (!Number.isFinite(amount) || amount <= 0) {
      err.textContent = t('coffee.amountError');
      custom.focus();
      return;
    }
    pay.disabled = true;
    pay.textContent = t('coffee.redirecting');
    try {
      const res = await api.post('/payments/create-checkout', { amount }, { soft: true });
      if (!res?.url) throw new Error('no url');
      window.location.href = res.url;
    } catch (e) {
      err.textContent = e?.message && e.message !== 'network' ? e.message : t('coffee.error');
      pay.disabled = false;
      pay.textContent = t('coffee.pay');
    }
  });
}

document.addEventListener('languagechange', () => applyTranslations());
