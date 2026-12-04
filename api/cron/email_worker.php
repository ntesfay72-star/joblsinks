<?php
declare(strict_types=1);
/**
 * Email queue worker. Run every minute:
 *   * * * * * php /var/www/api/cron/email_worker.php >> /var/log/email_worker.log 2>&1
 * Processes batches of 50 (SELECT … FOR UPDATE SKIP LOCKED, so overlapping runs are safe) for up to ~50 seconds,
 * which lets the 2s/8s/30s retry back-offs elapse inside a single run.
 */
require __DIR__ . '/_cli.php';

cron_run('email_worker', function () {
    $s = EmailQueueWorker::run(50, 50);
    return sprintf('sent=%d retry=%d failed=%d bounced=%d skipped=%d%s', $s['sent'], $s['retry'], $s['failed'], $s['bounced'], $s['skipped'], $s['throttled'] ? ' (throttled)' : '');
});
