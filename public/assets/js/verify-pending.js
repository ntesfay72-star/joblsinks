import { api } from '/assets/js/api.js';
import { initPage, $, showToast, errorMessage } from '/assets/js/utils.js';

const email = String(new URLSearchParams(location.search).get('email') || '').trim().toLowerCase();
const valid = /^[^\\s@]+@[^\\s@]+\\.[^\\s@]+$/.test(email);
const button = $('#resend-link');
const error = $('#pending-error');
const success = $('#pending-success');
let cooldown = 0;
let timer = null;

function showError(message) {
  error.textContent = message || '';
  error.classList.toggle('hidden', !message);
}
function startCooldown(seconds = 60) {
  clearInterval(timer);
  cooldown = seconds;
  button.disabled = true;
  const tick = () => {
    button.textContent = cooldown > 0 ? `Resend confirmation link (${cooldown}s)` : 'Resend confirmation link';
    if (cooldown <= 0) {
      clearInterval(timer);
      button.disabled = false;
    }
    cooldown -= 1;
  };
  tick();
  timer = setInterval(tick, 1000);
}

await initPage({});
if (!valid) {
  showError('The email address is missing. Please register again or sign in.');
  button.disabled = true;
} else {
  $('#pending-email').textContent = email;
  button.addEventListener('click', async () => {
    showError('');
    success.classList.add('hidden');
    button.disabled = true;
    try {
      await api.post('/auth/resend-signup-verification', { email }, { noRedirect: true });
      success.textContent = 'If this account needs confirmation, a new link has been sent. Please check your inbox.';
      success.classList.remove('hidden');
      startCooldown(60);
    } catch (err) {
      showError(errorMessage(err));
      if (err.status === 429) startCooldown(err.retryAfter || err.fields?.retry_after || 60);
      else button.disabled = false;
    }
  });
  startCooldown(60);
}
