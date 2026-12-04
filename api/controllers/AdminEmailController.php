<?php
declare(strict_types=1);

/** Email monitoring + SMTP tests. */
final class AdminEmailController
{
    public static function health(): void
    {
        AdminMiddleware::require('admin');
        $pdo = db();
        $counts = ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($pdo->query('SELECT status, COUNT(*) n FROM email_queue GROUP BY status')->fetchAll() as $r) $counts[$r['status']] = (int)$r['n'];
        $failed = $pdo->query("SELECT id, to_email, template, attempts, last_error, created_at FROM email_queue WHERE status='failed' ORDER BY id DESC LIMIT 20")->fetchAll();
        $sent = $pdo->query("SELECT id, to_email, template, sent_at FROM email_queue WHERE status='sent' ORDER BY sent_at DESC, id DESC LIMIT 20")->fetchAll();
        $errors = $pdo->query("SELECT last_error, COUNT(*) n, MAX(created_at) last_at FROM email_queue WHERE last_error IS NOT NULL AND last_error <> '' GROUP BY last_error ORDER BY last_at DESC LIMIT 5")->fetchAll();
        $oldest = $pdo->query("SELECT TIMESTAMPDIFF(SECOND, MIN(scheduled_at), NOW()) FROM email_queue WHERE status='pending' AND scheduled_at <= NOW()")->fetchColumn();
        Response::json([
            'counts' => $counts, 'failed' => $failed, 'sent' => $sent, 'last_errors' => $errors,
            'sent_today' => EmailService::sentToday(), 'daily_limit' => EmailService::dailyLimit(), 'gmail_limit' => 500,
            'per_minute_limit' => EmailService::perMinuteLimit(), 'oldest_pending_seconds' => $oldest !== null ? (int)$oldest : 0,
            'driver' => strtolower((string)env('MAIL_DRIVER', 'smtp')), 'from' => EmailService::fromAddress(),
        ]);
    }

    /** POST /admin/email/test {to?} (superadmin) */
    public static function test(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $in = Response::input();
        $to = trim((string)($in['to'] ?? '')) ?: (string)$admin['email'];
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) Response::error('Enter a valid email address', 422);
        $locale = in_array($in['locale'] ?? '', EmailTemplate::LOCALES, true) ? $in['locale'] : ($admin['locale'] ?? 'en');
        $r = EmailService::sendTest($to, (string)$locale);
        AuditLog::write((int)$admin['id'], 'email.test', null, null, ['to' => $to, 'ok' => $r['ok']]);
        if (!$r['ok']) Response::error('Send failed: ' . $r['error'], 502, ['driver' => $r['driver'] ?? null]);
        Response::json(['message' => ($r['driver'] ?? '') === 'log' ? 'Logged to storage/mail.log (MAIL_DRIVER=log)' : 'Test email sent', 'duration_ms' => $r['ms'], 'smtp' => $r['response']]);
    }

    /** POST /admin/email/retry/{id} — put a failed email back in the queue. */
    public static function retry(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        $u = db()->prepare("UPDATE email_queue SET status='pending', attempts=0, last_error=NULL, scheduled_at=NOW() WHERE id=? AND status='failed'");
        $u->execute([$id]);
        if ($u->rowCount() === 0) Response::error('Only failed emails can be retried', 404);
        AuditLog::write((int)$admin['id'], 'email.retry', 'email', $id);
        Response::json(['message' => 'Queued again']);
    }

    /** POST /notifications/test-email — development only: sends the test template to the signed-in user. */
    public static function selfTest(): void
    {
        $u = AuthMiddleware::require();
        if (env('APP_ENV') === 'production') Response::error('Not available in production', 404);
        $r = EmailService::sendTest((string)$u['email'], (string)($u['locale'] ?? 'en'));
        if (!$r['ok']) Response::error('Send failed: ' . $r['error'], 502);
        Response::json(['message' => 'Test email sent to ' . $u['email']]);
    }
}
