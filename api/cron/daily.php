<?php
declare(strict_types=1);
/**
 * Daily housekeeping (run once a day, e.g. 07:00):
 *   0 7 * * * php /var/www/api/cron/daily.php >> /var/log/daily.log 2>&1
 * - job.expiring_soon: employers whose active job closes within 3 days (once per job)
 * - account.profile_reminder: seekers with an incomplete profile after 3 days (at most once every 30 days)
 * - admin.daily_summary to super admins
 * - purges old email_log / error_logs / used tokens
 */
require __DIR__ . '/_cli.php';

cron_run('daily', function () {
    $pdo = db();
    $out = [];

    $jobs = $pdo->query("SELECT id FROM jobs WHERE status = 'active' AND expiring_notified = 0 AND deadline IS NOT NULL
                         AND deadline >= CURDATE() AND deadline <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($jobs as $id) {
        EventBus::emit('job.expiring_soon', ['job_id' => (int)$id]);
        $pdo->prepare('UPDATE jobs SET expiring_notified = 1 WHERE id = ?')->execute([$id]);
    }
    $out[] = 'expiring=' . count($jobs);

    $rem = 0;
    $users = $pdo->query("SELECT id, phone, bio, skills, resume, avatar FROM users
        WHERE role = 'seeker' AND suspended = 0 AND email_verified = 1 AND email_bounced = 0
          AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)
          AND (profile_reminded_at IS NULL OR profile_reminded_at < DATE_SUB(NOW(), INTERVAL 30 DAY)) LIMIT 2000")->fetchAll();
    foreach ($users as $u) {
        $parts = [$u['phone'], $u['bio'], $u['skills'], $u['resume'], $u['avatar']];
        $filled = count(array_filter($parts, fn($v) => trim((string)$v) !== ''));
        $pct = (int)round(100 * $filled / count($parts));
        if ($pct >= 80) continue;
        EventBus::emit('account.profile_reminder', ['user_id' => (int)$u['id'], 'percent' => $pct]);
        $pdo->prepare('UPDATE users SET profile_reminded_at = NOW() WHERE id = ?')->execute([$u['id']]);
        $rem++;
    }
    $out[] = "reminders=$rem";

    $one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
    $rev = $pdo->query("SELECT currency, SUM(amount) m FROM donations WHERE status='paid' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY) GROUP BY currency")->fetchAll();
    $revenue = $rev ? implode(', ', array_map(fn($r) => CurrencyService::formatMinor((int)$r['m'], $r['currency']), $rev)) : '0';
    EventBus::emit('admin.daily_summary', ['date' => date('Y-m-d'), 'metrics' => [
        'new_users' => $one('SELECT COUNT(*) FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)'),
        'new_jobs' => $one('SELECT COUNT(*) FROM jobs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)'),
        'applications' => $one('SELECT COUNT(*) FROM applications WHERE applied_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)'),
        'revenue' => $revenue,
        'failed_emails' => $one("SELECT COUNT(*) FROM email_queue WHERE status = 'failed'"),
        'errors' => $one('SELECT COUNT(*) FROM error_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)'),
    ]]);

    $pdo->exec('DELETE FROM email_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)');
    $pdo->exec('DELETE FROM error_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
    $pdo->exec('DELETE FROM email_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
    $pdo->exec("DELETE FROM email_queue WHERE status IN ('sent','skipped') AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    return implode(' ', $out);
});
