import { api, setSession, getUser, getToken } from '/assets/js/api.js';
import { initPage, $, showToast, errorMessage, t } from '/assets/js/utils.js';
import { getLanguage } from '/assets/js/i18n.js';

/** Only allow same-site relative redirects. */
function safeRedirect(fallback) {
  const r = new URLSearchParams(location.search).get('redirect');
  return r && r.startsWith('/') && !r.startsWith('//') ? r : fallback;
}
const home = (user) => (['admin', 'superadmin'].includes(user.role) ? '/admin/index.html' : user.role === 'employer' ? '/employer/my-jobs.html' : '/dashboard.html');

function setBusy(btn, busy) { btn.disabled = busy; btn.setAttribute('aria-busy', String(busy)); }
function showError(msg) {
  const box = $('#form-error');
  box.textContent = msg;
  box.classList.toggle('hidden', !msg);
}

function ValidatorStrong(value) { return value.length >= 8 && /[a-z]/.test(value) && /[A-Z]/.test(value) && /\d/.test(value); }

function clientValidate(form, { needName = false } = {}) {
  const email = form.email?.value.trim();
  if (email !== undefined && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return t('auth.invalidEmail');
  if (needName && !form.name.value.trim()) return t('auth.nameRequired');
  return null;
}

const handlers = {
  login(form) {
    // Demo credentials helper
    $('#fill-employer')?.addEventListener('click', () => { form.email.value = 'employer@demo.com'; form.password.value = 'password123'; });
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      showError('');
      const bad = clientValidate(form);
      if (bad) return showError(bad);
      const btn = $('button[type=submit]', form);
      setBusy(btn, true);
      try {
        const res = await api.post('/auth/login', { email: form.email.value.trim(), password: form.password.value }, { noRedirect: true });
        setSession(res.token, res.user);
        showToast(t('auth.welcome'), 'success');
        location.href = safeRedirect(home(res.user));
      } catch (err) {
        showError(err.status === 401 ? t('auth.invalidCredentials') : err.status === 429 ? t('auth.tooMany') : errorMessage(err));
        setBusy(btn, false);
      }
    });
  },

  register(form) {
    const goToPending = (email) => {
      const normalized = String(email || '').trim().toLowerCase();
      location.href = '/verify-pending.html?email=' + encodeURIComponent(normalized);
    };

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      showError('');
      const bad = clientValidate(form, { needName: true });
      if (bad) return showError(bad);
      if (!ValidatorStrong(form.password.value)) return showError('Use at least 8 characters with uppercase, lowercase and a number.');
      if (form.password.value !== form.confirm.value) return showError(t('auth.passwordMismatch'));
      const btn = $('button[type=submit]', form);
      setBusy(btn, true);
      try {
        const res = await api.post('/auth/register', {
          name: form.name.value.trim(),
          email: form.email.value.trim(),
          password: form.password.value,
          role: 'employer',
          locale: getLanguage(),
        }, { noRedirect: true });
        goToPending(res.email || form.email.value.trim());
      } catch (err) {
        if (err.status === 409 && err.code === 'verification_pending') {
          goToPending(form.email.value.trim());
        } else {
          showError(errorMessage(err));
        }
      } finally { setBusy(btn, false); }
    });

  },

  forgot(form) {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      showError('');
      const bad = clientValidate(form);
      if (bad) return showError(bad);
      const btn = $('button[type=submit]', form);
      setBusy(btn, true);
      try {
        await api.post('/auth/forgot-password', { email: form.email.value.trim() }, { noRedirect: true });
        showToast(t('auth.resetSent'), 'success');
      } catch (err) {
        showError(errorMessage(err));
      } finally { setBusy(btn, false); }
    });
  },

  reset(form) {
    const token = new URLSearchParams(location.search).get('token');
    if (!token) showError(t('auth.invalidToken'));
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      showError('');
      if (!token) return showError(t('auth.invalidToken'));
      if (form.password.value.length < 8) return showError(t('auth.passwordHint'));
      if (form.password.value !== form.confirm.value) return showError(t('auth.passwordMismatch'));
      const btn = $('button[type=submit]', form);
      setBusy(btn, true);
      try {
        await api.post('/auth/reset-password', { token, password: form.password.value }, { noRedirect: true });
        showToast(t('auth.resetDone'), 'success');
        setTimeout(() => { location.href = '/login.html'; }, 1200);
      } catch (err) {
        showError(err.status === 400 ? t('auth.invalidToken') : errorMessage(err));
        setBusy(btn, false);
      }
    });
  },
};

const page = document.body.dataset.page;
const ok = await initPage({});
if (ok) {
  const u = getUser();
  if (u && getToken() && page !== 'reset') location.replace(home(u));
  else handlers[page]?.($('#auth-form'));
}
