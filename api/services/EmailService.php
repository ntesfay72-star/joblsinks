<?php
declare(strict_types=1);

/**
 * Email delivery: queue (enqueue) + transport (PHPMailer/SMTP, or "log"/"mail" drivers) + bookkeeping.
 * Controllers never call this directly — they emit events (EventBus) handled by NotificationService.
 */
final class EmailService
{
    /** Back-off after failed attempt #1, #2, #3 (seconds). The 4th failure marks the email failed. */
    public const RETRY_DELAYS = [2, 8, 30];
    /** Never held back by the per-user hourly cap. */
    public const CRITICAL = ['auth.signup_otp', 'auth.verify_email', 'auth.verified', 'auth.reset_password', 'auth.password_changed', 'auth.new_device', 'system.test'];

    /* ---------------------------------------------------------------- queue */

    public static function enqueue(string $template, string $toEmail, array $data = [], ?int $userId = null,
                                   string $locale = 'en', ?string $dedupeKey = null, int $delaySeconds = 0): ?int
    {
        $toEmail = strtolower(trim($toEmail));
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL) || !EmailTemplate::exists($template)) return null;
        try {
            db()->prepare('INSERT INTO email_queue (user_id, to_email, template, locale, payload, dedupe_key, scheduled_at)
                           VALUES (?,?,?,?,?,?, DATE_ADD(NOW(), INTERVAL ? SECOND))')
                ->execute([$userId, $toEmail, $template, EmailTemplate::locale($locale),
                    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $dedupeKey, max(0, $delaySeconds)]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') return null; // duplicate dedupe_key -> already queued
            throw $e;
        }
        $id = (int)db()->lastInsertId();
        // Development convenience (no cron): flush this email when the request ends.
        if (env('MAIL_SYNC', '0') === '1' && $delaySeconds === 0) {
            register_shutdown_function(static fn() => EmailQueueWorker::processIds([$id]));
        }
        return $id;
    }

    /* ----------------------------------------------------------- limits */

    public static function sentLastMinute(): int
    {
        return (int)db()->query("SELECT COUNT(*) FROM email_log WHERE status='sent' AND created_at > (NOW() - INTERVAL 60 SECOND)")->fetchColumn();
    }

    public static function sentToday(): int
    {
        return (int)db()->query("SELECT COUNT(*) FROM email_log WHERE status='sent' AND created_at >= CURDATE()")->fetchColumn();
    }

    public static function dailyLimit(): int
    {
        return max(1, (int)Settings::get('email_daily_limit', '500'));
    }

    public static function perMinuteLimit(): int
    {
        return max(1, (int)env('MAIL_MAX_PER_MINUTE', '100'));
    }

    public static function userBlocked(?int $userId, string $template): bool
    {
        if (!$userId || in_array($template, self::CRITICAL, true)) return false;
        $limit = max(1, (int)Settings::get('email_per_user_hour', '10'));
        $s = db()->prepare("SELECT COUNT(*) FROM email_queue WHERE user_id = ? AND status='sent' AND sent_at > (NOW() - INTERVAL 1 HOUR)");
        $s->execute([$userId]);
        return (int)$s->fetchColumn() >= $limit;
    }

    /* ------------------------------------------------------ queue processing */

    /** Sends one claimed queue row. @return string sent|retry|failed|bounced|skipped */
    public static function processQueued(array $row): string
    {
        $pdo = db();
        $id = (int)$row['id'];
        $data = json_decode((string)($row['payload'] ?? '[]'), true) ?: [];
        $to = (string)$row['to_email'];

        if ($row['user_id']) {
            $u = $pdo->prepare('SELECT email, email_bounced, suspended FROM users WHERE id = ?');
            $u->execute([$row['user_id']]);
            $user = $u->fetch();
            if (!$user || ((int)$user['email_bounced'] === 1 && strtolower($user['email']) === $to)) {
                $pdo->prepare("UPDATE email_queue SET status='skipped', last_error=? WHERE id=?")
                    ->execute([$user ? 'recipient flagged as bounced' : 'user deleted', $id]);
                return 'skipped';
            }
        }

        $start = microtime(true);
        try {
            if ($row['template'] === 'auth.new_device' && empty($data['city'])) {
                $data['city'] = GeoIp::city((string)($data['ip'] ?? '')) ?? EmailTemplate::word('unknown', 'v', (string)$row['locale']);
            }
            $mail = EmailTemplate::render($row['template'], (string)$row['locale'], $data);
            $res = self::deliver($to, $mail['subject'], $mail['html'], $mail['text'], self::listHeaders($data));
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'permanent' => false, 'error' => $e->getMessage(), 'response' => null, 'code' => null];
        }
        $ms = (int)round((microtime(true) - $start) * 1000);
        $attempts = (int)$row['attempts'] + 1;

        if ($res['ok']) {
            $pdo->prepare("UPDATE email_queue SET status='sent', attempts=?, sent_at=NOW(), subject=?, last_error=NULL WHERE id=?")
                ->execute([$attempts, mb_substr($mail['subject'], 0, 255), $id]);
            self::log($id, $to, $row['template'], 'sent', null, $res['response'], $ms);
            return 'sent';
        }

        $err = mb_substr((string)$res['error'], 0, 1000);
        if ($res['permanent']) {
            $pdo->prepare("UPDATE email_queue SET status='failed', attempts=?, last_error=? WHERE id=?")->execute([$attempts, $err, $id]);
            $pdo->prepare('UPDATE users SET email_bounced = 1 WHERE email = ?')->execute([$to]); // stop sending to this address
            self::log($id, $to, $row['template'], 'bounced', $err, $res['response'], $ms);
            return 'bounced';
        }
        if ($attempts <= count(self::RETRY_DELAYS)) {
            $pdo->prepare("UPDATE email_queue SET status='pending', attempts=?, last_error=?, scheduled_at=DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id=?")
                ->execute([$attempts, $err, self::RETRY_DELAYS[$attempts - 1], $id]);
            self::log($id, $to, $row['template'], 'retry', $err, $res['response'], $ms);
            return 'retry';
        }
        $pdo->prepare("UPDATE email_queue SET status='failed', attempts=?, last_error=? WHERE id=?")->execute([$attempts, $err, $id]);
        self::log($id, $to, $row['template'], 'failed', $err, $res['response'], $ms);
        return 'failed';
    }

    private static function listHeaders(array $data): array
    {
        $h = [];
        if (!empty($data['unsubscribe_url'])) {
            $h['List-Unsubscribe'] = '<' . $data['unsubscribe_url'] . '>';
            $h['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }
        return $h;
    }

    public static function log(?int $queueId, string $to, string $template, string $status, ?string $error, ?string $smtp, int $ms): void
    {
        try {
            db()->prepare('INSERT INTO email_log (queue_id, to_email, template, status, error, smtp_response, duration_ms) VALUES (?,?,?,?,?,?,?)')
                ->execute([$queueId, $to, $template, $status, $error, $smtp !== null ? mb_substr($smtp, 0, 500) : null, $ms]);
        } catch (\Throwable $e) {
            error_log('email_log insert failed: ' . $e->getMessage());
        }
    }

    /* ------------------------------------------------------------- transport */

    private static function cfg(string ...$keys): ?string
    {
        foreach ($keys as $k) {
            $v = env($k);
            if ($v !== null && $v !== '') return $v;
        }
        return null;
    }

    public static function fromAddress(): string
    {
        return (string)self::cfg('MAIL_FROM_ADDRESS', 'MAIL_FROM', 'MAIL_USERNAME', 'MAIL_USER') ?: 'no-reply@localhost.invalid';
    }

    public static function fromName(): string
    {
        return str_replace(["\r", "\n"], '', (string)(self::cfg('MAIL_FROM_NAME') ?? Settings::get('site_name', 'JobSeeker')));
    }

    /**
     * Low-level send. @return array{ok:bool,permanent:bool,error:?string,response:?string,code:?int}
     */
    public static function deliver(string $to, string $subject, string $html, string $text, array $headers = []): array
    {
        $driver = strtolower((string)env('MAIL_DRIVER', 'smtp'));
        $subject = str_replace(["\r", "\n"], ' ', $subject);

        if ($driver === 'log') {
            $dir = dirname(__DIR__, 2) . '/storage';
            @mkdir($dir, 0775, true);
            $ok = @file_put_contents($dir . '/mail.log',
                '[' . date('c') . "] TO: $to\nSUBJECT: $subject\n$text\n" . str_repeat('-', 60) . "\n", FILE_APPEND | LOCK_EX) !== false;
            return ['ok' => $ok, 'permanent' => false, 'error' => $ok ? null : 'cannot write storage/mail.log', 'response' => 'logged', 'code' => null];
        }

        if ($driver === 'mail') {
            $b = 'b' . bin2hex(random_bytes(8));
            $h = 'From: ' . self::fromName() . ' <' . self::fromAddress() . ">\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$b\"";
            foreach ($headers as $k => $v) $h .= "\r\n$k: " . str_replace(["\r", "\n"], '', $v);
            $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
                  . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--";
            $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $h);
            return ['ok' => $ok, 'permanent' => false, 'error' => $ok ? null : 'mail() returned false', 'response' => null, 'code' => null];
        }

        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            return ['ok' => false, 'permanent' => false, 'error' => 'PHPMailer is not installed (run composer install)', 'response' => null, 'code' => null];
        }
        $m = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host = (string)self::cfg('MAIL_HOST') ?: 'smtp.gmail.com';
            $m->Port = (int)(self::cfg('MAIL_PORT') ?? 587);
            $m->SMTPAuth = true;
            $m->Username = (string)self::cfg('MAIL_USERNAME', 'MAIL_USER');
            $m->Password = str_replace(' ', '', (string)self::cfg('MAIL_PASSWORD', 'MAIL_PASS')); // App Passwords are shown with spaces
            $enc = strtolower((string)(self::cfg('MAIL_ENCRYPTION') ?? 'tls'));
            $m->SMTPSecure = $enc === 'ssl' ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $m->Timeout = 15;
            $m->CharSet = 'UTF-8';
            $m->Encoding = 'base64'; // safe for Amharic / Tigrinya
            $m->setFrom(self::fromAddress(), self::fromName());
            if ($rt = self::cfg('MAIL_REPLY_TO')) $m->addReplyTo($rt);
            $m->addAddress($to);
            $m->isHTML(true);
            $m->Subject = $subject;
            $m->Body = $html;
            $m->AltBody = $text;
            foreach ($headers as $k => $v) $m->addCustomHeader($k, str_replace(["\r", "\n"], '', $v));
            $m->send();
            $reply = $m->getSMTPInstance()->getLastReply();
            $m->smtpClose();
            return ['ok' => true, 'permanent' => false, 'error' => null, 'response' => trim($reply), 'code' => null];
        } catch (\Throwable $e) {
            $smtp = $m->getSMTPInstance();
            $err = method_exists($smtp, 'getError') ? $smtp->getError() : [];
            $code = isset($err['smtp_code']) && is_numeric($err['smtp_code']) ? (int)$err['smtp_code'] : null;
            $msg = $e->getMessage() . (!empty($err['detail']) ? ' — ' . $err['detail'] : '');
            try { $m->smtpClose(); } catch (\Throwable $ignore) {}
            return ['ok' => false, 'permanent' => self::isPermanent($code, $msg), 'error' => $msg,
                'response' => trim((string)($err['smtp_code_ex'] ?? '') . ' ' . (string)($err['detail'] ?? '')) ?: null, 'code' => $code];
        }
    }

    /** Permanent = the *recipient* was rejected (invalid mailbox/domain). Auth (535) or relay problems are not bounces. */
    public static function isPermanent(?int $code, string $message): bool
    {
        if (preg_match('/recipients? failed|recipient.*(rejected|refused)|user unknown|no such user|mailbox unavailable|does not exist/i', $message)) {
            return $code === null || ($code >= 500 && $code < 600);
        }
        return in_array($code, [550, 551, 553, 554], true) && !preg_match('/authenticat|credential|username|password|relay/i', $message);
    }

    /* ------------------------------------------------------------------ test */

    /** Sends the system.test template immediately (bypasses the queue). */
    public static function sendTest(string $to, string $locale = 'en'): array
    {
        $to = strtolower(trim($to));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Invalid email address', 'permanent' => false, 'response' => null, 'code' => null, 'ms' => 0];
        $t0 = microtime(true);
        $mail = EmailTemplate::render('system.test', $locale, [
            'name' => $to, 'time' => date('Y-m-d H:i:s T'),
            'cta_url' => rtrim((string)env('APP_URL', 'http://localhost:8000'), '/'),
            'prefs_url' => rtrim((string)env('APP_URL', 'http://localhost:8000'), '/') . '/profile.html',
            'unsubscribe_url' => rtrim((string)env('APP_URL', 'http://localhost:8000'), '/') . '/unsubscribe.html',
        ]);
        $res = self::deliver($to, $mail['subject'], $mail['html'], $mail['text']);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        self::log(null, $to, 'system.test', $res['ok'] ? 'sent' : 'failed', $res['error'], $res['response'], $ms);
        $res['ms'] = $ms;
        $res['driver'] = strtolower((string)env('MAIL_DRIVER', 'smtp'));
        return $res;
    }

    /** Connectivity check without sending (used by system health). */
    public static function checkConnection(): array
    {
        $driver = strtolower((string)env('MAIL_DRIVER', 'smtp'));
        if ($driver !== 'smtp') return ['ok' => true, 'message' => "driver=$driver (no SMTP connection needed)"];
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) return ['ok' => false, 'message' => 'PHPMailer not installed'];
        $m = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host = (string)self::cfg('MAIL_HOST') ?: 'smtp.gmail.com';
            $m->Port = (int)(self::cfg('MAIL_PORT') ?? 587);
            $m->SMTPAuth = true;
            $m->Username = (string)self::cfg('MAIL_USERNAME', 'MAIL_USER');
            $m->Password = str_replace(' ', '', (string)self::cfg('MAIL_PASSWORD', 'MAIL_PASS'));
            $m->SMTPSecure = strtolower((string)(self::cfg('MAIL_ENCRYPTION') ?? 'tls')) === 'ssl' ? 'ssl' : 'tls';
            $m->Timeout = 10;
            $ok = $m->smtpConnect();
            $m->smtpClose();
            return ['ok' => $ok, 'message' => $ok ? 'SMTP login OK' : 'SMTP login failed'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
