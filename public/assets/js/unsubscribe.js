// One-click unsubscribe. The email link opens this page; the page POSTs the signed token (so link scanners that only
// issue GET requests never unsubscribe anyone by accident).
import { api } from '/assets/js/api.js';
import { initPage, $, escapeHtml, t, applyTranslations } from '/assets/js/utils.js';

await initPage({});
const token = new URLSearchParams(location.search).get('token') || '';
const catLabel = (c) => t('emailSettings.cat.' + c);
let last = null;

function paint() {
  if (!last) return;
  if (last.error) {
    $('#st-icon').textContent = '⚠️';
    $('#st-title').textContent = t('unsub.failedTitle');
    $('#st-text').textContent = t('unsub.failedText');
    $('#st-actions').innerHTML = `<a class="btn" href="/login.html?redirect=${encodeURIComponent('/profile.html')}">${escapeHtml(t('unsub.manage'))}</a>`;
    return;
  }
  $('#st-icon').textContent = '✅';
  $('#st-title').textContent = t('unsub.doneTitle');
  $('#st-text').textContent = t('unsub.doneText', { email: last.email, categories: (last.categories || []).map(catLabel).join(', ') });
  $('#st-actions').innerHTML = `<a class="btn btn-ghost" href="/login.html?redirect=${encodeURIComponent('/profile.html')}">${escapeHtml(t('unsub.manage'))}</a>`;
}

try {
  last = await api.post('/unsubscribe?token=' + encodeURIComponent(token), {}, { noRedirect: true });
} catch { last = { error: true }; }
paint();
applyTranslations();
document.addEventListener('languagechange', paint);
