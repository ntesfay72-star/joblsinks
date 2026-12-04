// PWA: service-worker registration, offline banner and install button.
import { t, applyTranslations } from '/assets/js/i18n.js';

let started = false;
let deferredPrompt = null;

function banner() {
  let b = document.getElementById('offline-banner');
  if (!b) {
    b = document.createElement('div');
    b.id = 'offline-banner';
    b.className = 'offline-banner hidden';
    b.setAttribute('role', 'status');
    b.setAttribute('data-i18n', 'pwa.offline');
    document.body.prepend(b);
    applyTranslations(b.parentElement);
  }
  return b;
}

export function initPwa() {
  if (started) return;
  started = true;

  const b = banner();
  const update = () => b.classList.toggle('hidden', navigator.onLine);
  window.addEventListener('online', () => { update(); document.dispatchEvent(new CustomEvent('app:online')); });
  window.addEventListener('offline', update);
  update();

  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferredPrompt = e;
    document.getElementById('install-app')?.classList.remove('hidden');
  });
  document.getElementById('install-app')?.addEventListener('click', async () => {
    if (!deferredPrompt) return;
    deferredPrompt.prompt();
    await deferredPrompt.userChoice.catch(() => {});
    deferredPrompt = null;
    document.getElementById('install-app')?.classList.add('hidden');
  });
  window.addEventListener('appinstalled', () => document.getElementById('install-app')?.classList.add('hidden'));

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js').catch((e) => console.warn(t('pwa.swFailed'), e));
  }
}
