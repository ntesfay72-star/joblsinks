import { api, getUser, updateStoredUser } from '/assets/js/api.js';
import { $, showToast, errorMessage, loadScript } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';
import { escapeHtml, confirmDialog } from '/assets/js/admin-ui.js';

const QR_LIB = 'https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js';

export default async function init() {
  const form = $('#settings-form');
  const FLAGS = ['enable_recommendations', 'enable_weekly_digest', 'allow_employer_registration', 'require_email_verification', 'auto_approve', 'maintenance_mode'];
  const TEXT = ['site_name', 'logo_url', 'favicon_url', 'support_email', 'support_phone', 'default_language', 'donation_amounts', 'max_resume_mb', 'max_jobs_per_employer', 'email_per_user_hour', 'email_daily_limit', 'match_threshold'];
  try {
    const res = await api.get('/admin/settings', { fresh: true });
    const s = res.data;
    const opts = res.currencies.map((c) => `<option value="${c}">${c}</option>`).join('');
    form.default_currency.innerHTML = opts;
    form.donation_currency.innerHTML = opts;
    TEXT.forEach((k) => { if (form[k]) form[k].value = s[k] ?? ''; });
    form.default_currency.value = s.default_currency;
    form.donation_currency.value = s.donation_currency;
    FLAGS.forEach((k) => { form[k].checked = s[k] === '1'; });
    const types = String(s.allowed_file_types || '').split(',');
    form.querySelectorAll('input[name="ft"]').forEach((c) => { c.checked = types.includes(c.value); });
  } catch (e) { showToast(errorMessage(e), 'error'); }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('button[type=submit]', form);
    const body = {};
    TEXT.concat(['default_currency', 'donation_currency']).forEach((k) => { body[k] = form[k].value.trim(); });
    FLAGS.forEach((k) => { body[k] = form[k].checked ? '1' : '0'; });
    body.allowed_file_types = [...form.querySelectorAll('input[name="ft"]:checked')].map((c) => c.value).join(',');
    if (body.maintenance_mode === '1' && !(await confirmDialog(t('admin.set.maintenanceConfirm'), { danger: true }))) return;
    btn.disabled = true;
    try { await api.put('/admin/settings', body); showToast(t('admin.saved'), 'success'); }
    catch (ex) { showToast(errorMessage(ex), 'error'); }
    finally { btn.disabled = false; }
  });

  /* ---- 2FA ---- */
  const box = $('#twofa');
  let enabled = false;
  try { enabled = !!Number((await api.get('/profile', { fresh: true })).user.totp_enabled); } catch { /* ignore */ }

  const renderState = () => {
    box.innerHTML = enabled
      ? `<p>🔐 ${escapeHtml(t('admin.twofa.on'))}</p>
         <form id="tf-off" class="inline-form"><input name="code" inputmode="numeric" pattern="\\d{6}" maxlength="6" placeholder="123456" aria-label="${escapeHtml(t('admin.twofa.code'))}" required>
         <button class="btn btn-danger btn-sm" type="submit">${escapeHtml(t('admin.twofa.disable'))}</button></form>`
      : `<p class="muted">${escapeHtml(t('admin.twofa.off'))}</p><button id="tf-start" class="btn btn-sm" type="button">${escapeHtml(t('admin.twofa.setup'))}</button>`;
    $('#tf-start')?.addEventListener('click', startSetup);
    $('#tf-off')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      try { await api.post('/admin/2fa/disable', { code: e.target.code.value.trim() }); enabled = false; showToast(t('admin.saved'), 'success'); renderState(); }
      catch (ex) { showToast(errorMessage(ex), 'error'); }
    });
  };

  async function startSetup() {
    try {
      const res = await api.post('/admin/2fa/setup', {});
      box.innerHTML = `<p>${escapeHtml(t('admin.twofa.scan'))}</p><div id="qr" class="qr"></div>
        <p class="small">${escapeHtml(t('admin.twofa.manual'))}: <code>${escapeHtml(res.secret)}</code></p>
        <form id="tf-on" class="inline-form"><input name="code" inputmode="numeric" pattern="\\d{6}" maxlength="6" placeholder="123456" aria-label="${escapeHtml(t('admin.twofa.code'))}" required>
        <button class="btn btn-sm" type="submit">${escapeHtml(t('admin.twofa.enable'))}</button></form>`;
      try { await loadScript(QR_LIB); new window.QRCode($('#qr'), { text: res.uri, width: 180, height: 180 }); }
      catch { $('#qr').innerHTML = `<p class="muted small">${escapeHtml(t('admin.twofa.noQr'))}</p><code class="small" style="word-break:break-all">${escapeHtml(res.uri)}</code>`; }
      $('#tf-on').addEventListener('submit', async (e) => {
        e.preventDefault();
        try { await api.post('/admin/2fa/enable', { code: e.target.code.value.trim() }); enabled = true; updateStoredUser({ ...getUser(), totp_enabled: 1 }); showToast(t('admin.saved'), 'success'); renderState(); }
        catch (ex) { showToast(errorMessage(ex), 'error'); }
      });
    } catch (ex) { showToast(errorMessage(ex), 'error'); }
  }
  renderState();
  document.addEventListener('languagechange', renderState);
}
