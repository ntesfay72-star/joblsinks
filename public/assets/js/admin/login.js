import { api, setSession } from '/assets/js/api.js';
import { $, showToast, errorMessage } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';

export default async function init() {
  const form = $('#auth-form');
  const err = $('#form-error');
  const show = (m) => { err.textContent = m; err.classList.toggle('hidden', !m); };
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    show('');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.value.trim())) return show(t('auth.invalidEmail'));
    const btn = $('button[type=submit]', form);
    btn.disabled = true;
    try {
      const res = await api.post('/admin/login', {
        email: form.email.value.trim(), password: form.password.value, code: form.code.value.trim(),
      }, { noRedirect: true });
      if (res.requires_2fa) {
        $('#code-group').classList.remove('hidden');
        form.code.focus();
        show(t('admin.enterCode'));
        btn.disabled = false;
        return;
      }
      setSession(res.token, res.user);
      const r = new URLSearchParams(location.search).get('redirect');
      location.href = r && r.startsWith('/admin/') ? r : '/admin/index.html';
    } catch (ex) {
      show(ex.status === 401 ? t('auth.invalidCredentials') : errorMessage(ex));
      btn.disabled = false;
    }
  });
}
