<?php
declare(strict_types=1);

final class AdminController
{
    private static function me(array $a): int { return (int)$a['id']; }

    private static function like(string $s): string { return '%' . addcslashes($s, '%_\\') . '%'; }

    private static function user(int $id): array
    {
        $s = db()->prepare('SELECT id, name, email, role, suspended FROM users WHERE id = ?');
        $s->execute([$id]);
        $u = $s->fetch();
        if (!$u) Response::error('User not found', 404);
        return $u;
    }

    /** Admins may manage seekers/employers; only a super admin may touch admins; nobody touches super admins or themselves. */
    public static function canManage(array $actor, array $target): bool
    {
        return (int)$target["id"] !== (int)$actor["id"] && $target["role"] !== "superadmin" && !($target["role"] === "admin" && $actor["role"] !== "superadmin");
    }

    private static function assertCanManage(array $actor, array $target): void
    {
        if ((int)$target['id'] === (int)$actor['id']) Response::error('You cannot perform this action on your own account', 403);
        if ($target['role'] === 'superadmin') Response::error('Super admin accounts cannot be modified', 403);
        if ($target['role'] === 'admin' && $actor['role'] !== 'superadmin') Response::error('Only a super admin can manage admins', 403);
    }

    /* ---------------- session helpers ---------------- */
    public static function csrf(): void
    {
        $t = AdminMiddleware::issueCsrf();
        Response::json(['token' => $t]);
    }

    public static function refresh(): void
    {
        $admin = AdminMiddleware::require('admin');
        AuditLog::$logged = true; // token refreshes are not audit-worthy
        Response::json(['token' => AuthMiddleware::issueToken($admin), 'user' => $admin]);
    }

    /* ---------------- dashboard ---------------- */
    public static function stats(): void
    {
        AdminMiddleware::require('admin');
        $pdo = db();
        $range = preg_match('/^(\d{1,3})d$/', (string)($_GET['range'] ?? '30d'), $m) ? min(365, max(7, (int)$m[1])) : 30;
        $one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();

        $totals = [
            'users' => $one('SELECT COUNT(*) FROM users'),
            'jobs' => $one('SELECT COUNT(*) FROM jobs'),
            'applications' => $one('SELECT COUNT(*) FROM applications'),
            'revenue' => self::revenueInDefault(),
            'revenue_currency' => CurrencyService::defaultCode(),
            'pending_jobs' => $one("SELECT COUNT(*) FROM jobs WHERE status = 'pending'"),
            'open_reports' => $one("SELECT COUNT(*) FROM job_reports WHERE status = 'open'"),
        ];

        // registrations per day
        $r = $pdo->prepare('SELECT DATE(created_at) AS d, COUNT(*) AS n FROM users WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY) GROUP BY d');
        $r->execute([$range - 1]);
        $byDay = array_column($r->fetchAll(), 'n', 'd');
        $regLabels = $regValues = [];
        for ($i = $range - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $regLabels[] = $d;
            $regValues[] = (int)($byDay[$d] ?? 0);
        }

        // jobs per ISO week, last 12 weeks
        $w = $pdo->query('SELECT YEARWEEK(created_at, 3) AS w, COUNT(*) AS n FROM jobs WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 12 WEEK) GROUP BY w')->fetchAll();
        $byWeek = array_column($w, 'n', 'w');
        $wkLabels = $wkValues = [];
        for ($i = 11; $i >= 0; $i--) {
            $dt = (new DateTime('monday this week'))->modify("-$i week");
            $wkLabels[] = $dt->format('M j');
            $wkValues[] = (int)($byWeek[(int)$dt->format('oW')] ?? 0);
        }

        $roles = array_fill_keys(['seeker', 'employer', 'admin', 'superadmin'], 0);
        foreach ($pdo->query('SELECT role, COUNT(*) AS n FROM users GROUP BY role')->fetchAll() as $row) $roles[$row['role']] = (int)$row['n'];
        $apps = array_fill_keys(['pending', 'reviewed', 'accepted', 'rejected'], 0);
        foreach ($pdo->query('SELECT status, COUNT(*) AS n FROM applications GROUP BY status')->fetchAll() as $row) $apps[$row['status']] = (int)$row['n'];

        Response::json([
            'range' => $range,
            'totals' => $totals,
            'registrations' => ['labels' => $regLabels, 'values' => $regValues],
            'jobs_weekly' => ['labels' => $wkLabels, 'values' => $wkValues],
            'roles' => ['labels' => array_keys($roles), 'values' => array_values($roles)],
            'applications_status' => ['labels' => array_keys($apps), 'values' => array_values($apps)],
        ]);
    }

    /* ---------------- users ---------------- */
    /** WHERE for the users list / CSV export / "email selected". @return array{0:string,1:array} */
    public static function userFilter(array $q): array
    {
        $where = [];
        $params = [];
        $text = trim((string)($q['q'] ?? ''));
        if ($text !== '') { $where[] = '(name LIKE ? OR email LIKE ?)'; $params[] = self::like($text); $params[] = self::like($text); }
        if (in_array($q['role'] ?? '', ['seeker', 'employer', 'admin', 'superadmin'], true)) { $where[] = 'role = ?'; $params[] = $q['role']; }
        foreach (['verified' => 'email_verified', 'suspended' => 'suspended', 'bounced' => 'email_bounced'] as $key => $col) {
            if (isset($q[$key]) && in_array((string)$q[$key], ['0', '1'], true)) { $where[] = "$col = ?"; $params[] = (int)$q[$key]; }
        }
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }

    /** Paid donations of every currency, converted to the default currency (approximate; see Analytics for per-currency totals). */
    private static function revenueInDefault(): float
    {
        $def = CurrencyService::defaultCode();
        $sum = 0.0;
        foreach (db()->query("SELECT currency, SUM(amount) m FROM donations WHERE status = 'paid' GROUP BY currency")->fetchAll() as $r) {
            $major = CurrencyService::fromMinor((int)$r['m'], (string)$r['currency']);
            $sum += CurrencyService::convert($major, (string)$r['currency'], $def) ?? $major;
        }
        return round($sum, 2);
    }

    public static function users(): void
    {
        AdminMiddleware::require('admin');
        [$page, $limit, $offset] = Response::paging(20);
        [$w, $params] = self::userFilter($_GET);
        $c = db()->prepare("SELECT COUNT(*) FROM users $w");
        $c->execute($params);
        $stmt = db()->prepare(
            "SELECT id, name, email, role, locale, suspended, email_verified, email_bounced, last_login, created_at FROM users $w ORDER BY id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute($params);
        Response::paginated($stmt->fetchAll(), $page, $limit, (int)$c->fetchColumn());
    }

    public static function suspend(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        $t = self::user($id);
        self::assertCanManage($admin, $t);
        $in = Response::input();
        $suspend = array_key_exists('suspended', $in) ? (int)(!empty($in['suspended'])) : (int)!$t['suspended'];
        db()->prepare('UPDATE users SET suspended = ? WHERE id = ?')->execute([$suspend, $id]);
        AuditLog::write(self::me($admin), $suspend ? 'user.suspend' : 'user.unsuspend', 'user', $id, ['email' => $t['email']]);
        EventBus::emit($suspend ? 'account.suspended' : 'account.reactivated', ['user_id' => $id, 'reason' => trim((string)($in['reason'] ?? ''))]);
        Response::json(['suspended' => (bool)$suspend, 'message' => $suspend ? 'User suspended' : 'User reactivated']);
    }

    public static function deleteUser(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        $t = self::user($id);
        self::assertCanManage($admin, $t);
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        AuditLog::write(self::me($admin), 'user.delete', 'user', $id, ['email' => $t['email'], 'role' => $t['role']]);
        Cache::flush('jobs', 'suggest');
        Response::json(['message' => 'User deleted']);
    }

    public static function changeRole(int $id): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $t = self::user($id);
        self::assertCanManage($admin, $t);
        $in = Response::input();
        Validator::make($in)->required('role')->in('role', ['seeker', 'employer', 'admin'])->validate();
        db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$in['role'], $id]);
        AuditLog::write(self::me($admin), 'user.role_change', 'user', $id, ['email' => $t['email'], 'from' => $t['role'], 'to' => $in['role']]);
        if ($t['role'] !== $in['role']) EventBus::emit('account.role_changed', ['user_id' => $id, 'role' => $in['role']]);
        Response::json(['message' => 'Role updated']);
    }

    public static function impersonate(int $id): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $t = self::user($id);
        if ($t['role'] === 'superadmin' || (int)$t['id'] === (int)$admin['id']) Response::error('This account cannot be impersonated', 403);
        if ((int)$t['suspended'] === 1) Response::error('Cannot impersonate a suspended user', 403);

        AuditLog::write(self::me($admin), 'user.impersonate', 'user', $id, ['event' => 'IMPERSONATION STARTED', 'email' => $t['email']]);
        $user = ['id' => $t['id'], 'name' => $t['name'], 'email' => $t['email'], 'role' => $t['role']];
        // short-lived (1 h) token carrying the impersonated_by claim
        Response::json(['token' => AuthMiddleware::issueToken($user, 3600, ['imp' => (int)$admin['id']]), 'user' => $user]);
    }

    /** POST /admin/impersonation/end — called with the impersonation token right before the UI restores the admin session. */
    public static function endImpersonation(): void
    {
        $u = AuthMiddleware::require();
        if (empty($u['impersonated_by'])) Response::error('Not an impersonation session', 400);
        AuditLog::write((int)$u['impersonated_by'], 'user.impersonate_end', 'user', (int)$u['id'], ['event' => 'IMPERSONATION ENDED', 'email' => $u['email']]);
        Response::json(['message' => 'Impersonation ended']);
    }

    /* ---------------- admin accounts (superadmin) ---------------- */
    public static function admins(): void
    {
        AdminMiddleware::require('superadmin');
        $rows = db()->query("SELECT id, name, email, role, suspended, last_login, totp_enabled, created_at FROM users WHERE role IN ('admin','superadmin') ORDER BY role DESC, id")->fetchAll();
        Response::json(['data' => $rows]);
    }

    public static function createAdmin(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $in = Response::input();
        Validator::make($in)->required('name', 'email', 'password')->email('email')->max('name', 120)->strongPassword('password')->validate();
        $email = strtolower(trim($in['email']));
        $e = db()->prepare('SELECT id FROM users WHERE email = ?');
        $e->execute([$email]);
        if ($e->fetch()) Response::error('Email already registered', 409);
        db()->prepare("INSERT INTO users (name, email, password, role) VALUES (?,?,?, 'admin')")
            ->execute([trim($in['name']), $email, password_hash($in['password'], PASSWORD_BCRYPT)]);
        $id = (int)db()->lastInsertId();
        AuditLog::write(self::me($admin), 'admin.create', 'user', $id, ['email' => $email]);
        Response::json(['id' => $id, 'message' => 'Admin created'], 201);
    }

    /* ---------------- jobs moderation ---------------- */
    public static function jobs(): void
    {
        AdminMiddleware::require('admin');
        [$page, $limit, $offset] = Response::paging(20);
        $status = (string)($_GET['status'] ?? 'pending');
        if ($status === 'approved') $status = 'active'; // approving publishes the job as 'active'
        $where = [];
        $params = [];
        if ($status === 'reported') { $where[] = 'COALESCE(rp.n, 0) > 0'; }
        elseif (in_array($status, ['pending', 'rejected', 'active', 'closed', 'draft'], true)) { $where[] = 'j.status = ?'; $params[] = $status; }
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') { $where[] = '(j.title LIKE ? OR u.name LIKE ?)'; $params[] = self::like($q); $params[] = self::like($q); }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $from = "FROM jobs j JOIN users u ON u.id = j.employer_id JOIN categories cat ON cat.id = j.category_id
                 LEFT JOIN (SELECT job_id, COUNT(*) AS n FROM job_reports WHERE status = 'open' GROUP BY job_id) rp ON rp.job_id = j.id";

        $c = db()->prepare("SELECT COUNT(*) $from $w");
        $c->execute($params);
        // reported jobs are always shown first
        $stmt = db()->prepare(
            "SELECT j.id, j.title, j.location, j.job_type, j.status, j.views, j.created_at, j.currency, j.rejection_reason, cat.name AS category,
                    u.name AS employer, COALESCE(NULLIF(u.company_name,''), u.name) AS company, COALESCE(rp.n, 0) AS open_reports
             $from $w ORDER BY (COALESCE(rp.n, 0) > 0) DESC, j.created_at DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute($params);
        Response::paginated($stmt->fetchAll(), $page, $limit, (int)$c->fetchColumn());
    }

    public static function jobRow(int $id): array { return self::job($id); }

    private static function job(int $id): array
    {
        $s = db()->prepare('SELECT id, title, employer_id, status FROM jobs WHERE id = ?');
        $s->execute([$id]);
        $j = $s->fetch();
        if (!$j) Response::error('Job not found', 404);
        return $j;
    }

    public const REJECT_CODES = ['spam', 'wrong_category', 'incomplete', 'duplicate', 'other'];

    /** Shared by single + bulk approval. */
    public static function approveOne(array $admin, int $id): void
    {
        $j = self::job($id);
        db()->prepare("UPDATE jobs SET status = 'active', rejection_reason = NULL, expiring_notified = 0 WHERE id = ?")->execute([$id]);
        Notifier::push((int)$j['employer_id'], 'job_approved', ['job_id' => $id, 'title' => $j['title']]);
        AuditLog::write(self::me($admin), 'job.approve', 'job', $id, ['title' => $j['title']]);
        EventBus::emit('job.approved', ['job_id' => $id]);
        EventBus::emit('job.new_match', ['job_id' => $id]);
    }

    /** Validates {reason_code, note}; returns [code, note, english text stored in jobs.rejection_reason]. */
    public static function rejectionInput(array $in): array
    {
        Validator::make($in)->required('reason_code')->in('reason_code', self::REJECT_CODES)->max('note', 500)->validate();
        $code = (string)$in['reason_code'];
        $note = trim((string)($in['note'] ?? $in['reason'] ?? ''));
        if ($code === 'other' && $note === '') Response::error('Please describe the reason', 422);
        $text = EmailTemplate::word('reject', $code, 'en') . ($note !== '' && $code !== 'other' ? ': ' . $note : ($code === 'other' ? $note : ''));
        return [$code, $note, mb_substr($text, 0, 500)];
    }

    public static function rejectOne(array $admin, int $id, string $code, string $note, string $text): void
    {
        $j = self::job($id);
        db()->prepare("UPDATE jobs SET status = 'rejected', rejection_reason = ? WHERE id = ?")->execute([$text, $id]);
        Notifier::push((int)$j['employer_id'], 'job_rejected', ['job_id' => $id, 'title' => $j['title'], 'reason' => $text]);
        AuditLog::write(self::me($admin), 'job.reject', 'job', $id, ['title' => $j['title'], 'reason' => $text]);
        EventBus::emit('job.rejected', ['job_id' => $id, 'reason_code' => $code, 'note' => $note]);
    }

    public static function approveJob(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        self::approveOne($admin, $id);
        Cache::flush('jobs', 'suggest');
        Response::json(['message' => 'Job approved']);
    }

    public static function rejectJob(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        [$code, $note, $text] = self::rejectionInput(Response::input());
        self::rejectOne($admin, $id, $code, $note, $text);
        Cache::flush('jobs', 'suggest');
        Response::json(['message' => 'Job rejected']);
    }

    public static function deleteJob(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        $j = self::job($id);
        db()->prepare('DELETE FROM jobs WHERE id = ?')->execute([$id]);
        AuditLog::write(self::me($admin), 'job.delete', 'job', $id, ['title' => $j['title']]);
        Cache::flush('jobs', 'suggest');
        Response::json(['message' => 'Job deleted']);
    }

    /* ---------------- categories ---------------- */
    private static function categoryInput(): array
    {
        $in = Response::input();
        Validator::make($in)->required('name')->max('name', 100)->max('icon', 20)->validate();
        return [trim($in['name']), ($in['icon'] ?? '') !== '' ? trim($in['icon']) : '💼'];
    }

    public static function createCategory(): void
    {
        $admin = AdminMiddleware::require('admin');
        [$name, $icon] = self::categoryInput();
        db()->prepare('INSERT INTO categories (name, icon) VALUES (?,?)')->execute([$name, $icon]);
        $id = (int)db()->lastInsertId();
        Cache::flush('categories', 'jobs');
        AuditLog::write(self::me($admin), 'category.create', 'category', $id, ['name' => $name]);
        Response::json(['id' => $id, 'message' => 'Category created'], 201);
    }

    public static function updateCategory(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        [$name, $icon] = self::categoryInput();
        $u = db()->prepare('UPDATE categories SET name = ?, icon = ? WHERE id = ?');
        $u->execute([$name, $icon, $id]);
        $e = db()->prepare('SELECT 1 FROM categories WHERE id = ?');
        $e->execute([$id]);
        if (!$e->fetchColumn()) Response::error('Category not found', 404);
        Cache::flush('categories', 'jobs');
        AuditLog::write(self::me($admin), 'category.update', 'category', $id, ['name' => $name]);
        Response::json(['message' => 'Category updated']);
    }

    public static function deleteCategory(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        $c = db()->prepare('SELECT COUNT(*) FROM jobs WHERE category_id = ?');
        $c->execute([$id]);
        if ((int)$c->fetchColumn() > 0) Response::error('This category is used by jobs and cannot be deleted', 409);
        $d = db()->prepare('DELETE FROM categories WHERE id = ?');
        $d->execute([$id]);
        if ($d->rowCount() === 0) Response::error('Category not found', 404);
        Cache::flush('categories');
        AuditLog::write(self::me($admin), 'category.delete', 'category', $id);
        Response::json(['message' => 'Category deleted']);
    }

    /* ---------------- donations / audit ---------------- */
    public static function donations(): void
    {
        AdminMiddleware::require('admin');
        [$page, $limit, $offset] = Response::paging(20);
        $st = (string)($_GET['status'] ?? '');
        $st = in_array($st, ['paid', 'pending', 'failed', 'refunded'], true) ? $st : '';
        $cnt = db()->prepare('SELECT COUNT(*) FROM donations' . ($st !== '' ? ' WHERE status = ?' : ''));
        $cnt->execute($st !== '' ? [$st] : []);
        $total = (int)$cnt->fetchColumn();
        $per = db()->query("SELECT currency, COALESCE(SUM(amount),0) AS minor, COUNT(*) AS n FROM donations WHERE status = 'paid' GROUP BY currency ORDER BY currency")->fetchAll();
        $summary = [];
        foreach ($per as $r) {
            $summary[] = ['currency' => $r['currency'], 'total' => round(CurrencyService::fromMinor((int)$r['minor'], $r['currency']), 2), 'count' => (int)$r['n']];
        }
        $stmt = db()->prepare(
            'SELECT d.id, d.amount, d.currency, d.status, d.stripe_session_id, d.donor_email, d.created_at, d.refunded_at, u.name AS user_name
             FROM donations d LEFT JOIN users u ON u.id = d.user_id' . ($st !== '' ? ' WHERE d.status = ?' : '') . ' ORDER BY d.id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute($st !== '' ? [$st] : []);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) $r['major'] = CurrencyService::fromMinor((int)$r['amount'], (string)$r['currency']);
        Response::paginated($rows, $page, $limit, $total, ['summary' => $summary]);
    }

    public static function auditLogs(): void
    {
        AdminMiddleware::require('admin');
        [$page, $limit, $offset] = Response::paging(25);
        $where = '';
        $params = [];
        $action = trim((string)($_GET['action'] ?? ''));
        if ($action !== '') { $where = 'WHERE a.action LIKE ?'; $params[] = self::like($action); }
        $c = db()->prepare("SELECT COUNT(*) FROM audit_logs a $where");
        $c->execute($params);
        $stmt = db()->prepare(
            "SELECT a.id, a.action, a.target_type, a.target_id, a.meta, a.ip, a.created_at, u.name AS admin_name, u.email AS admin_email
             FROM audit_logs a LEFT JOIN users u ON u.id = a.admin_id $where ORDER BY a.id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) $r['meta'] = $r['meta'] ? json_decode($r['meta'], true) : new stdClass();
        Response::paginated($rows, $page, $limit, (int)$c->fetchColumn());
    }

    /* ---------------- settings (superadmin) + public subset ---------------- */
    /* ---------------- 2FA (TOTP) for the signed-in super admin ---------------- */
    public static function twoFaSetup(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $secret = Totp::generateSecret();
        db()->prepare('UPDATE users SET totp_secret = ?, totp_enabled = 0 WHERE id = ?')->execute([$secret, $admin['id']]);
        $issuer = (string)Settings::get('site_name', 'JobSeeker');
        AuditLog::write(self::me($admin), '2fa.setup', 'user', self::me($admin));
        Response::json(['secret' => $secret, 'uri' => Totp::uri($secret, $admin['email'], $issuer)]);
    }

    private static function checkCode(array $admin, array $in): void
    {
        $s = db()->prepare('SELECT totp_secret FROM users WHERE id = ?');
        $s->execute([$admin['id']]);
        $secret = (string)$s->fetchColumn();
        if ($secret === '' || !Totp::verify($secret, (string)($in['code'] ?? ''))) Response::error('Invalid authentication code', 422);
    }

    public static function twoFaEnable(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        self::checkCode($admin, Response::input());
        db()->prepare('UPDATE users SET totp_enabled = 1 WHERE id = ?')->execute([$admin['id']]);
        AuditLog::write(self::me($admin), '2fa.enable', 'user', self::me($admin));
        Response::json(['message' => '2FA enabled']);
    }

    public static function twoFaDisable(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        self::checkCode($admin, Response::input());
        db()->prepare('UPDATE users SET totp_enabled = 0, totp_secret = NULL WHERE id = ?')->execute([$admin['id']]);
        AuditLog::write(self::me($admin), '2fa.disable', 'user', self::me($admin));
        Response::json(['message' => '2FA disabled']);
    }

    /* ---------------- backup (superadmin) ---------------- */
    public static function backup(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $dir = (string)env('BACKUP_PATH', dirname(__DIR__, 2) . '/storage/backups');
        if ($dir !== '' && $dir[0] === '.') $dir = dirname(__DIR__, 2) . '/' . ltrim($dir, './');
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) Response::error('Backup directory is not writable', 500);

        $sql = self::mysqldump();
        $method = 'mysqldump';
        if ($sql === null) { $sql = self::phpDump(); $method = 'php'; }

        $name = 'backup_' . date('Ymd_His') . '.sql.gz';
        $gz = gzencode($sql, 9);
        if (@file_put_contents($dir . '/' . $name, $gz) === false) Response::error('Could not write the backup file', 500);
        @chmod($dir . '/' . $name, 0640);

        AuditLog::write(self::me($admin), 'backup.create', 'system', null, ['file' => $name, 'bytes' => strlen($gz), 'method' => $method]);
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Backup-Name: ' . $name);
        header('Content-Length: ' . strlen($gz));
        echo $gz;
        exit;
    }

    /** Runs mysqldump WITHOUT a shell (argument array) and passes the password via the environment. */
    private static function mysqldump(): ?string
    {
        if (env('BACKUP_USE_MYSQLDUMP', '1') === '0' || !function_exists('proc_open')) return null;
        if (in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) return null;

        $cmd = [
            (string)env('MYSQLDUMP_PATH', 'mysqldump'), '--single-transaction', '--routines', '--no-tablespaces',
            '--host=' . env('DB_HOST', '127.0.0.1'), '--port=' . env('DB_PORT', '3306'),
            '--user=' . env('DB_USER', 'root'), (string)env('DB_NAME', 'job_seeker'),
        ];
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['MYSQL_PWD' => (string)env('DB_PASS', ''), 'PATH' => (string)getenv('PATH')]);
        if (!is_resource($proc)) return null;
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        return ($code === 0 && is_string($out) && strlen($out) > 100) ? $out : null;
    }

    /** Pure-PHP dump used when mysqldump is unavailable. */
    private static function phpDump(): string
    {
        $pdo = db();
        $q = fn(string $id) => '`' . str_replace('`', '``', $id) . '`';
        $out = '-- JobSeeker backup ' . date('c') . "\n-- Generated by PHP fallback dumper\n"
             . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as [$t]) {
            $create = $pdo->query('SHOW CREATE TABLE ' . $q($t))->fetch(PDO::FETCH_NUM);
            $out .= 'DROP TABLE IF EXISTS ' . $q($t) . ";\n" . $create[1] . ";\n\n";
            $stmt = $pdo->query('SELECT * FROM ' . $q($t));
            $cols = null;
            $batch = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols ??= implode(',', array_map($q, array_keys($row)));
                $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
                if (count($batch) >= 200) {
                    $out .= 'INSERT INTO ' . $q($t) . " ($cols) VALUES\n" . implode(",\n", $batch) . ";\n";
                    $batch = [];
                }
            }
            if ($batch) $out .= 'INSERT INTO ' . $q($t) . " ($cols) VALUES\n" . implode(",\n", $batch) . ";\n";
            $out .= "\n";
        }
        return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
    }
}
