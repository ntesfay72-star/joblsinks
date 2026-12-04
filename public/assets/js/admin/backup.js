import { downloadFile } from '/assets/js/api.js';
import { $, showToast, errorMessage } from '/assets/js/utils.js';
import { t } from '/assets/js/i18n.js';

export default async function init() {
  const btn = $('#run-backup');
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    btn.textContent = t('admin.backupRunning');
    try {
      await downloadFile('/admin/backup', 'backup.sql.gz', 'POST');
      showToast(t('admin.backupDone'), 'success');
    } catch (e) { showToast(errorMessage(e), 'error'); }
    finally { btn.disabled = false; btn.textContent = t('admin.backupRun'); }
  });
}
