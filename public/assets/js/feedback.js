// Floating "Feedback" link + modal form → POST /api/feedback
import { api, getUser } from '/assets/js/api.js';
import { t, applyTranslations } from '/assets/js/i18n.js';
import { openModal, showToast, errorMessage, escapeHtml } from '/assets/js/utils.js';

export function initFeedback() {
  if (document.querySelector('.feedback-fab')) return;
  const fab = document.createElement('button');
  fab.type = 'button';
  fab.className = 'feedback-fab';
  fab.setAttribute('data-i18n', 'feedback.open');
  document.body.appendChild(fab);
  applyTranslations(document.body);

  fab.addEventListener('click', () => {
    const user = getUser();
    const m = openModal(`
      <h2>${escapeHtml(t('feedback.title'))}</h2>
      <form id="fb-form" novalidate>
        <div class="form-group"><label for="fb-rating">${escapeHtml(t('feedback.rating'))}</label>
          <select id="fb-rating" name="rating"><option value="">—</option>
            ${[5, 4, 3, 2, 1].map((n) => `<option value="${n}">${'★'.repeat(n)}${'☆'.repeat(5 - n)}</option>`).join('')}</select></div>
        <div class="form-group"><label for="fb-msg">${escapeHtml(t('feedback.message'))}</label>
          <textarea id="fb-msg" name="message" maxlength="2000" required dir="auto"></textarea></div>
        ${user ? '' : `<div class="form-group"><label for="fb-email">${escapeHtml(t('auth.email'))} <span class="muted">(${escapeHtml(t('common.optional'))})</span></label>
          <input id="fb-email" name="email" type="email" autocomplete="email"></div>`}
        <div class="field-error" id="fb-error" role="alert"></div>
        <button class="btn btn-block" type="submit">${escapeHtml(t('common.submit'))}</button>
      </form>`);
    m.el.querySelector('#fb-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.target;
      const err = m.el.querySelector('#fb-error');
      err.textContent = '';
      if (f.message.value.trim().length < 5) { err.textContent = t('feedback.tooShort'); return; }
      const btn = f.querySelector('button[type=submit]');
      btn.disabled = true;
      try {
        await api.post('/feedback', {
          message: f.message.value.trim(), rating: f.rating.value, email: f.email?.value.trim() || '',
        }, { noRedirect: true, keepCache: true });
        m.close();
        showToast(t('feedback.thanks'), 'success');
      } catch (ex) { err.textContent = errorMessage(ex); btn.disabled = false; }
    });
  });
}
