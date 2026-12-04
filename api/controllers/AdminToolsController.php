<?php
declare(strict_types=1);

/** Bulk actions, exports, analytics, system health and refunds for the admin panel. */
final class AdminToolsController
{
    private const BULK_MAX = 200;
    private const EMAIL_WARN = 500;

    private static function ids(array $in): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])), fn($i) => $i > 0)));
        if (!$ids) Response::error('Select at least one item', 422);
        if (count($ids) > self::BULK_MAX) Response::error('You can act on at most ' . self::BULK_MAX . ' items at once', 422);
        return $ids;
    }

    private static function userRow(int $id): ?array
    {
        $s = db()->prepare('SELECT id, name, email, role, suspended FROM users WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /* ---------- users ---------- */
    /** POST /admin/users/bulk {action: suspend|reactivate|delete|force_reset|mark_verified, ids:[]} */
    public static function usersBulk(): void
    {
        $admin = AdminMiddleware::require('admin');
        $in = Response::input();
        Validator::make($in)->required('action')->in('action', ['suspend', 'reactivate', 'delete', 'force_reset', 'mark_verified'])->validate();
        $action = (string)$in['action'];
        $done = 0;
        $skipped = 0;
        foreach (self::ids($in) as $id) {
            $t = self::userRow($id);
            if (!$t || !AdminController::canManage($admin, $t)) { $skipped++; continue; }
            switch ($action) {
                case 'suspend':
                case 'reactivate':
                    $s = (int)($action === 'suspend');
                    db()->prepare('UPDATE users SET suspended = ? WHERE id = ?')->execute([$s, $id]);
                    EventBus::emit($s ? 'account.suspended' : 'account.reactivated', ['user_id' => $id, 'reason' => trim((string)($in['reason'] ?? ''))]);
                    break;
                case 'delete':
                    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
                    break;
                case 'mark_verified':
                    db()->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$id]);
                    break;
                case 'force_reset':
                    $token = bin2hex(random_bytes(32));
                    db()->prepare('DELETE FROM password_resets WHERE email = ?')->execute([$t['email']]);
                    db()->prepare('INSERT INTO password_resets (email, token, expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 1 HOUR))')->execute([$t['email'], hash('sha256', $token)]);
                    EventBus::emit('auth.reset_password', ['user_id' => $id, 'token' => $token]);
                    break;
            }
            $done++;
        }
        AuditLog::write((int)$admin['id'], 'user.bulk', 'user', null, ['action' => $action, 'done' => $done, 'skipped' => $skipped, 'ids' => array_slice(self::ids($in), 0, 50)]);
        if ($action === 'delete') Cache::flush('jobs', 'suggest');
        Response::json(['done' => $done, 'skipped' => $skipped, 'message' => "$done updated" . ($skipped ? ", $skipped skipped (not permitted)" : '')]);
    }

    /** POST /admin/users/email {ids?:[], filter?:{…}, subject, message, confirm?:bool} */
    public static function usersEmail(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $in = Response::input();
        Validator::make($in)->required('subject', 'message')->max('subject', 150)->max('message', 5000)->validate();
        if (!empty($in['ids'])) {
            $ids = self::ids($in);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $s = db()->prepare("SELECT id FROM users WHERE id IN ($ph) AND suspended = 0 AND email_bounced = 0");
            $s->execute($ids);
        } else {
            [$w, $p] = AdminController::userFilter((array)($in['filter'] ?? []));
            $w .= ($w ? ' AND' : 'WHERE') . ' suspended = 0 AND email_bounced = 0';
            $s = db()->prepare("SELECT id FROM users $w LIMIT 20000");
            $s->execute($p);
        }
        $recipients = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        if (!$recipients) Response::error('No deliverable recipients match', 422);
        $n = count($recipients);
        if ($n > self::EMAIL_WARN && empty($in['confirm'])) {
            Response::json(['needs_confirm' => true, 'recipients' => $n,
                'message' => "This will queue $n emails. Gmail allows about 500 per day; the queue will pause at your daily limit and continue tomorrow."], 409);
        }
        $batch = bin2hex(random_bytes(4));
        foreach ($recipients as $uid) {
            EventBus::emit('admin.message', ['user_id' => $uid, 'subject' => (string)$in['subject'], 'message' => (string)$in['message'], 'batch' => $batch]);
        }
        AuditLog::write((int)$admin['id'], 'users.email', 'user', null, ['recipients' => $n, 'subject' => mb_substr((string)$in['subject'], 0, 100)]);
        Response::json(['queued' => $n, 'message' => "$n emails queued"]);
    }

    /** GET /admin/users/export — CSV honouring the same filters as the list. */
    public static function usersExport(): void
    {
        $admin = AdminMiddleware::require('admin');
        [$w, $p] = AdminController::userFilter($_GET);
        $s = db()->prepare("SELECT id, name, email, role, locale, email_verified, suspended, email_bounced, last_login, created_at FROM users $w ORDER BY id LIMIT 50000");
        $s->execute($p);
        AuditLog::write((int)$admin['id'], 'users.export', 'user', null, ['filters' => array_intersect_key($_GET, array_flip(['q', 'role', 'verified', 'suspended', 'bounced']))]);
        self::csv('users-' . date('Ymd') . '.csv', ['id', 'name', 'email', 'role', 'locale', 'email_verified', 'suspended', 'email_bounced', 'last_login', 'created_at'], $s);
    }

    /** Streams CSV; guards against spreadsheet formula injection. */
    private static function csv(string $filename, array $header, iterable $rows): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header);
        foreach ($rows as $r) {
            fputcsv($out, array_map(function ($v) {
                $v = (string)($v ?? '');
                return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v) ? "'" . $v : $v;
            }, array_values($r)));
        }
        fclose($out);
        exit;
    }

    /* ---------- jobs ---------- */
    /** POST /admin/jobs/bulk {action: approve|reject, ids:[], reason_code?, note?} */
    public static function jobsBulk(): void
    {
        $admin = AdminMiddleware::require('admin');
        $in = Response::input();
        Validator::make($in)->required('action')->in('action', ['approve', 'reject'])->validate();
        $ids = self::ids($in);
        $rej = $in['action'] === 'reject' ? AdminController::rejectionInput($in) : null;
        $done = 0;
        foreach ($ids as $id) {
            $s = db()->prepare('SELECT status FROM jobs WHERE id = ?');
            $s->execute([$id]);
            $st = $s->fetchColumn();
            if ($st === false || !in_array($st, ['pending', 'rejected', 'active'], true)) continue;
            if ($rej) AdminController::rejectOne($admin, $id, $rej[0], $rej[1], $rej[2]);
            else AdminController::approveOne($admin, $id);
            $done++;
        }
        Cache::flush('jobs', 'suggest');
        AuditLog::write((int)$admin['id'], 'job.bulk', 'job', null, ['action' => $in['action'], 'done' => $done]);
        Response::json(['done' => $done, 'message' => "$done jobs updated"]);
    }

    /* ---------- analytics ---------- */
    private static function range(): array
    {
        $days = max(7, min(365, (int)($_GET['days'] ?? 30)));
        return [$days, date('Y-m-d', strtotime('-' . ($days - 1) . ' days'))];
    }

    private static function series(string $sql, string $from, int $days): array
    {
        $s = db()->prepare($sql);
        $s->execute([$from]);
        $map = [];
        foreach ($s->fetchAll() as $r) $map[$r['d']] = (float)$r['n'];
        $labels = $values = [];
        for ($i = 0; $i < $days; $i++) {
            $d = date('Y-m-d', strtotime("$from +$i days"));
            $labels[] = $d;
            $values[] = $map[$d] ?? 0;
        }
        return ['labels' => $labels, 'values' => $values];
    }

    private static function analyticsData(): array
    {
        [$days, $from] = self::range();
        $pdo = db();
        $reg = self::series('SELECT DATE(created_at) d, COUNT(*) n FROM users WHERE created_at >= ? GROUP BY d', $from, $days);
        $app = self::series('SELECT DATE(applied_at) d, COUNT(*) n FROM applications WHERE applied_at >= ? GROUP BY d', $from, $days);

        $rev = $pdo->prepare("SELECT currency, SUM(amount) minor, COUNT(*) n FROM donations WHERE status = 'paid' AND created_at >= ? GROUP BY currency ORDER BY currency");
        $rev->execute([$from]);
        $revenue = array_map(fn($r) => ['currency' => $r['currency'], 'total' => round(CurrencyService::fromMinor((int)$r['minor'], $r['currency']), 2), 'count' => (int)$r['n']], $rev->fetchAll());

        // top skills: count dictionary terms inside active job titles + descriptions
        $dict = require __DIR__ . '/../config/skills.php';
        $counts = array_fill_keys($dict, 0);
        $jobs = $pdo->query("SELECT LOWER(CONCAT(title, ' ', description)) t FROM jobs WHERE status = 'active' ORDER BY id DESC LIMIT 2000");
        foreach ($jobs as $j) {
            foreach ($dict as $sk) {
                $re = '/(?<![\p{L}\p{N}])' . preg_quote($sk, '/') . '(?![\p{L}\p{N}])/u';
                if (preg_match($re, $j['t'])) $counts[$sk]++;
            }
        }
        arsort($counts);
        $top = [];
        foreach (array_slice($counts, 0, 10, true) as $k => $n) if ($n > 0) $top[] = ['skill' => $k, 'count' => $n];

        $one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
        $funnel = [
            ['step' => 'registered', 'count' => $one("SELECT COUNT(*) FROM users WHERE role = 'seeker'")],
            ['step' => 'verified', 'count' => $one("SELECT COUNT(*) FROM users WHERE role = 'seeker' AND email_verified = 1")],
            ['step' => 'applied', 'count' => $one('SELECT COUNT(DISTINCT user_id) FROM applications')],
            ['step' => 'accepted', 'count' => $one("SELECT COUNT(DISTINCT user_id) FROM applications WHERE status = 'accepted'")],
        ];
        return ['days' => $days, 'registrations' => $reg, 'applications' => $app, 'revenue' => $revenue, 'top_skills' => $top, 'funnel' => $funnel];
    }

    public static function analytics(): void
    {
        AdminMiddleware::require('superadmin');
        Response::json(self::analyticsData());
    }

    public static function analyticsExport(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $d = self::analyticsData();
        $rows = [];
        foreach ($d['registrations']['labels'] as $i => $day) $rows[] = ['daily', $day, 'registrations', $d['registrations']['values'][$i]];
        foreach ($d['applications']['labels'] as $i => $day) $rows[] = ['daily', $day, 'applications', $d['applications']['values'][$i]];
        foreach ($d['revenue'] as $r) $rows[] = ['revenue', $r['currency'], 'total', $r['total']];
        foreach ($d['top_skills'] as $r) $rows[] = ['skill', $r['skill'], 'jobs', $r['count']];
        foreach ($d['funnel'] as $r) $rows[] = ['funnel', $r['step'], 'users', $r['count']];
        AuditLog::write((int)$admin['id'], 'analytics.export', null, null, ['days' => $d['days']]);
        self::csv('analytics-' . date('Ymd') . '.csv', ['section', 'key', 'metric', 'value'], $rows);
    }

    /* ---------- system health ---------- */
    public static function systemHealth(): void
    {
        AdminMiddleware::require('admin');
        $pdo = db();
        $dbSize = $pdo->query('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
        $root = dirname(__DIR__, 2);
        $free = @disk_free_space($root);
        $total = @disk_total_space($root);
        $errors = $pdo->query('SELECT id, level, message, context, created_at FROM error_logs ORDER BY id DESC LIMIT 15')->fetchAll();
        $cron = $pdo->query('SELECT name, last_run_at AS last_run, status AS last_status, message FROM cron_runs ORDER BY name')->fetchAll();
        $failed = (int)$pdo->query("SELECT COUNT(*) FROM email_queue WHERE status = 'failed'")->fetchColumn();
        Response::json([
            'php' => PHP_VERSION, 'mysql' => (string)$pdo->query('SELECT VERSION()')->fetchColumn(),
            'disk_free' => $free !== false ? (int)$free : null, 'disk_total' => $total !== false ? (int)$total : null,
            'db_size' => (int)$dbSize, 'failed_emails' => $failed, 'errors' => $errors, 'cron' => $cron,
            'cron_expected' => ['email_worker' => 120, 'daily' => 90000, 'currency_refresh' => 90000],
            'time' => date('c'),
        ]);
    }

    /** POST /admin/system-health/check — active probes. */
    public static function runCheck(): void
    {
        AdminMiddleware::require('superadmin');
        $checks = [];
        $run = function (string $name, callable $fn) use (&$checks) {
            $t = microtime(true);
            try { $detail = $fn(); $ok = true; } catch (\Throwable $e) { $ok = false; $detail = $e->getMessage(); }
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => (string)$detail, 'ms' => (int)round((microtime(true) - $t) * 1000)];
        };
        $run('database', function () { db()->query('SELECT 1'); return 'Connected'; });
        $run('smtp', function () {
            if (strtolower((string)env('MAIL_DRIVER', 'smtp')) !== 'smtp') return 'Driver is "' . env('MAIL_DRIVER', 'smtp') . '" (no SMTP connection needed)';
            $r = EmailService::checkConnection();
            if (empty($r['ok'])) throw new \RuntimeException((string)($r['message'] ?? 'SMTP connection failed'));
            return 'Connected and authenticated';
        });
        $run('stripe', function () {
            if (!env('STRIPE_SECRET_KEY')) throw new \RuntimeException('STRIPE_SECRET_KEY is not set');
            stripeClient()->balance->retrieve();
            return 'API key accepted';
        });
        $run('file_write', function () {
            $dirs = [dirname(__DIR__, 2) . '/storage', dirname(__DIR__) . '/cache'];
            foreach ($dirs as $d) {
                if (!is_dir($d)) @mkdir($d, 0775, true);
                $f = $d . '/.healthcheck';
                if (@file_put_contents($f, 'ok') === false) throw new \RuntimeException("Cannot write to $d");
                @unlink($f);
            }
            return 'storage/ and api/cache/ are writable';
        });
        Response::json(['checks' => $checks, 'ok' => !in_array(false, array_column($checks, 'ok'), true)]);
    }

    /* ---------- refunds ---------- */
    public static function refund(int $id): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $s = db()->prepare('SELECT * FROM donations WHERE id = ?');
        $s->execute([$id]);
        $d = $s->fetch();
        if (!$d) Response::error('Donation not found', 404);
        if ($d['status'] === 'refunded') Response::error('Already refunded', 409);
        if ($d['status'] !== 'paid') Response::error('Only paid donations can be refunded', 422);
        $pi = $d['payment_intent'];
        try {
            $client = stripeClient();
            if (!$pi) { // older rows: look the intent up from the checkout session
                $pi = $client->checkout->sessions->retrieve($d['stripe_session_id'])->payment_intent ?? null;
                if (!is_string($pi) || $pi === '') Response::error('No payment found for this donation', 422);
            }
            $refund = $client->refunds->create(['payment_intent' => $pi], ['idempotency_key' => 'refund-donation-' . $id]);
        } catch (\Throwable $e) {
            OpsLog::error('Stripe refund failed: ' . $e->getMessage(), 'donation ' . $id);
            Response::error('Stripe could not refund this payment: ' . $e->getMessage(), 502);
        }
        db()->prepare("UPDATE donations SET status='refunded', refund_id = ?, refunded_at = NOW(), payment_intent = COALESCE(payment_intent, ?) WHERE id = ?")
            ->execute([$refund->id, $pi, $id]);
        AuditLog::write((int)$admin['id'], 'donation.refund', 'donation', $id, ['refund_id' => $refund->id, 'amount' => (int)$d['amount'], 'currency' => $d['currency']]);
        EventBus::emit('pay.refunded', ['donation_id' => $id]);
        Response::json(['message' => 'Refund issued', 'refund_id' => $refund->id]);
    }
}
