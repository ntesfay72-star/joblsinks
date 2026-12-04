// Landing page for the verification / change-email link. The link opens this page (not the API) so mail scanners
// that prefetch URLs cannot burn the single-use token; the page itself calls GET /api/auth/verify-email.
import { api, getUser, getToken, updateStoredUser, setSession } from '/assets/js/api.js';
import { initPage, $, showToast, errorMessage, t, applyTranslations } from '/assets/js/utils.js';

const COOLDOWN = 60;

function show(icon, titleKey, textKey, vars = {}) {
  $('#st-icon').textContent = icon;
  $('#st-title').textContent = t(titleKey);
  $('#st-text').textContent = textKey ? t(textKey, vars) : '';
}
const actions = (html) => { $('#st-actions').innerHTML = html; applyTranslations($('#st-actions')); };

await initPage({});
const token = new URLSearchParams(location.search).get('token') || '';
const signedIn = !!(getUser() && getToken());
const home = () => { const user = getUser(); return user ? (['admin','superadmin'].includes(user.role) ? '/admin/index.html' : ({ employer: '/employer/my-jobs.html', seeker: '/dashboard.html' }[user.role] || '/index.html')) : '/login.html'; };

function failure() {
  show('⚠️', 'verify.failedTitle', 'verify.failedText');
  if (!signedIn) {
    actions(`<a class="btn" href="/login.html?redirect=${encodeURIComponent('/profile.html')}" data-i18n="verify.loginToResend"></a>`);
    return;
  }
  actions('<button id="resend" class="btn" type="button" data-i18n="emailSettings.resend"></button>');
  let left = 0, timer = null;
  const btn = $('#resend');
  const tick = () => {
    btn.disabled = left > 0;
    btn.textContent = left > 0 ? t('verify.resendIn', { s: left }) : t('emailSettings.resend');
    if (left > 0) { left -= 1; timer = setTimeout(tick, 1000); }
  };
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try { await api.post('/auth/send-verification', {}); showToast(t('emailSettings.sent'), 'success'); left = COOLDOWN; }
    catch (err) { left = err.status === 429 ? (err.fields?.retry_after || COOLDOWN) : 5; showToast(err.status === 429 ? t('emailSettings.wait') : errorMessage(err), 'error'); }
    clearTimeout(timer); tick();
  });
}

if (!/^[a-f0-9]{64}$/.test(token)) {
  failure();
} else {
  try {
    const res = await api.get('/auth/verify-email?token=' + token, { noRedirect: true, fresh: true });
    if (res.token && res.user) setSession(res.token, res.user);
    else if (signedIn) updateStoredUser({ ...getUser(), email_verified: 1, ...(res.type === 'change_email' ? { email: res.email } : {}) });
    show('✅', res.type === 'change_email' ? 'verify.changedTitle' : 'verify.okTitle', res.type === 'change_email' ? 'verify.changedText' : 'verify.okText');
    if (res.type === 'verify' && res.token && res.user) {
      actions('<p class="hint">Your email is confirmed. Redirecting you to your account…</p>');
      setTimeout(() => location.replace(home()), 1100);
    } else {
      actions(`<a class="btn" href="${home()}" data-i18n="${signedIn ? 'verify.continue' : 'nav.login'}"></a>`);
    }
  } catch (err) {
    if (err.status === 409) { show('⚠️', 'verify.failedTitle', 'verify.inUse'); actions(`<a class="btn btn-ghost" href="/profile.html" data-i18n="nav.profile"></a>`); }
    else failure();
  }
}
applyTranslations();
document.addEventListener('languagechange', () => location.reload());
