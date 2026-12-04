<?php
declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Maps domain events to email templates. The only place that decides who gets which email.
 *   Controller -> EventBus::emit('app.status_changed', [...]) -> NotificationService::handle -> EmailService::enqueue
 *
 * Event name == template key. Categories (user-toggleable in Profile -> Email settings):
 *   applications | employer | job_alerts | reminders ; null = transactional (always sent).
 */
final class NotificationService
{
    public const CATEGORIES = ['applications', 'employer', 'job_alerts', 'reminders'];

    private const CATEGORY = [
        'app.submitted_seeker' => 'applications', 'app.status_changed' => 'applications', 'app.job_closed' => 'applications',
        'app.submitted_employer' => 'employer', 'app.withdrawn' => 'employer',
        'job.approved' => 'employer', 'job.rejected' => 'employer', 'job.expiring_soon' => 'employer',
        'job.new_match' => 'job_alerts', 'job.weekly_digest' => 'job_alerts',
        'account.profile_reminder' => 'reminders',
    ];

    public static function register(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        EventBus::on('*', [self::class, 'handle']);
    }

    /* ------------------------------------------------------------ helpers */

    public static function link(string $path): string
    {
        return rtrim((string)env('APP_URL', 'http://localhost:8000'), '/') . '/' . ltrim($path, '/');
    }

    private static function secret(): string
    {
        $s = (string)env('JWT_SECRET', '');
        if (strlen($s) < 16) throw new \RuntimeException('JWT_SECRET missing');
        return $s;
    }

    public static function unsubToken(int $userId, string $cat = 'all'): string
    {
        return JWT::encode(['typ' => 'unsub', 'uid' => $userId, 'cat' => $cat, 'iat' => time(), 'exp' => time() + 365 * 86400], self::secret(), 'HS256');
    }

    /** @return array{uid:int,cat:string}|null */
    public static function decodeUnsub(string $token): ?array
    {
        try {
            $p = JWT::decode($token, new Key(self::secret(), 'HS256'));
            return (($p->typ ?? '') === 'unsub') ? ['uid' => (int)$p->uid, 'cat' => (string)$p->cat] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function user(int $id): ?array
    {
        $s = db()->prepare('SELECT id,name,email,locale,role,email_verified,email_bounced,suspended,notify_prefs,digest_frequency,skills,bio,created_at FROM users WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public static function wants(array $u, ?string $cat): bool
    {
        if ($cat === null) return true;
        $prefs = json_decode((string)($u['notify_prefs'] ?? ''), true);
        return !is_array($prefs) || ($prefs[$cat] ?? true) !== false;
    }

    private static function send(string $tpl, array $u, array $data, ?string $dedupe = null, ?string $to = null): ?int
    {
        $cat = self::CATEGORY[$tpl] ?? null;
        if ((int)($u['email_bounced'] ?? 0) === 1 && $to === null) return null;
        if (!self::wants($u, $cat)) return null;
        $data += [
            'name' => $u['name'] ?? '',
            'prefs_url' => self::link('/profile.html#email-settings'),
            'unsubscribe_url' => self::link('/unsubscribe.html?token=' . rawurlencode(self::unsubToken((int)$u['id'], $cat ?? 'all'))),
        ];
        return EmailService::enqueue($tpl, $to ?? $u['email'], $data, (int)$u['id'], (string)($u['locale'] ?? 'en'), $dedupe);
    }

    private static function browser(string $ua): string
    {
        $b = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\/|Opera/', $ua) ? 'Opera' : (preg_match('/Firefox\//', $ua) ? 'Firefox'
            : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'Unknown browser'))));
        $os = preg_match('/Windows/', $ua) ? 'Windows' : (preg_match('/Android/', $ua) ? 'Android' : (preg_match('/iPhone|iPad|iOS/', $ua) ? 'iOS'
            : (preg_match('/Mac OS X|Macintosh/', $ua) ? 'macOS' : (preg_match('/Linux/', $ua) ? 'Linux' : ''))));
        return trim("$b" . ($os ? " / $os" : ''));
    }

    private static function application(int $id): ?array
    {
        $s = db()->prepare("SELECT a.id, a.status, a.job_id, a.user_id AS seeker_id, j.title AS job_title, j.employer_id,
                COALESCE(NULLIF(e.company_name,''), e.name) AS company, s.name AS seeker_name
            FROM applications a JOIN jobs j ON j.id = a.job_id JOIN users e ON e.id = j.employer_id JOIN users s ON s.id = a.user_id WHERE a.id = ?");
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    private static function job(int $id): ?array
    {
        $s = db()->prepare("SELECT j.id, j.title, j.description, j.location, j.deadline, j.employer_id, j.rejection_reason, c.name AS category,
                COALESCE(NULLIF(e.company_name,''), e.name) AS company
            FROM jobs j JOIN users e ON e.id = j.employer_id LEFT JOIN categories c ON c.id = j.category_id WHERE j.id = ?");
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /* ------------------------------------------------------------ dispatcher */

    public static function handle(string $event, array $p): void
    {
        switch ($event) {
            /* ---- authentication ---- */
            case 'auth.signup_otp':
                if ($u = self::user((int)$p['user_id'])) {
                    self::send($event, $u, ['otp' => (string)$p['otp'], 'expires_minutes' => '10'], null, (string)$u['email']);
                }
                break;
            case 'auth.verify_email':
                if ($u = self::user((int)$p['user_id'])) {
                    self::send($event, $u, ['cta_url' => self::link('/verify-email.html?token=' . rawurlencode((string)$p['token']))], null, $p['email'] ?? null);
                }
                break;
            case 'auth.verified':
                if ($u = self::user((int)$p['user_id'])) self::send($event, $u, ['cta_url' => self::link('/index.html')]);
                break;
            case 'auth.new_device':
                if ($u = self::user((int)$p['user_id'])) {
                    self::send($event, $u, [
                        'ip' => (string)($p['ip'] ?? ''), 'browser' => self::browser((string)($p['user_agent'] ?? '')),
                        'time' => date('Y-m-d H:i T'), 'cta_url' => self::link('/forgot-password.html'),
                    ]);
                }
                break;
            case 'auth.reset_password':
                if ($u = self::user((int)$p['user_id'])) {
                    self::send($event, $u, ['cta_url' => self::link('/reset-password.html?token=' . rawurlencode((string)$p['token']))]);
                }
                break;
            case 'auth.password_changed':
                if ($u = self::user((int)$p['user_id'])) self::send($event, $u, ['cta_url' => self::link('/login.html')]);
                break;

            /* ---- applications ---- */
            case 'app.submitted_seeker':
            case 'app.submitted_employer':
            case 'app.status_changed':
            case 'app.withdrawn':
                self::handleApplication($event, (int)$p['application_id']);
                break;
            case 'app.job_closed':
                self::jobClosed((int)$p['job_id']);
                break;

            /* ---- jobs ---- */
            case 'job.new_match':
                self::fanoutMatches((int)$p['job_id']);
                break;
            case 'job.weekly_digest':
                self::digest($p);
                break;
            case 'job.approved':
            case 'job.rejected':
            case 'job.expiring_soon':
                self::handleJob($event, $p);
                break;

            /* ---- account ---- */
            case 'account.suspended':
                if ($u = self::user((int)$p['user_id'])) {
                    self::send($event, $u, [
                        'reason' => trim((string)($p['reason'] ?? '')) ?: EmailTemplate::word('none', 'v', (string)$u['locale']),
                        'support_email' => Settings::get('support_email', ''), 'cta_url' => self::link('/login.html'),
                    ]);
                }
                break;
            case 'account.reactivated':
                if ($u = self::user((int)$p['user_id'])) self::send($event, $u, ['cta_url' => self::link('/login.html')]);
                break;
            case 'account.role_changed':
                if ($u = self::user((int)$p['user_id'])) {
                    $role = (string)($p['role'] ?? $u['role']);
                    self::send($event, $u, ['role' => EmailTemplate::word('role', $role, (string)$u['locale']),
                        'cta_url' => self::link(in_array($role, ['admin', 'superadmin'], true) ? '/admin/index.html' : ($role === 'employer' ? '/employer/my-jobs.html' : '/dashboard.html'))]);
                }
                break;
            case 'account.profile_reminder':
                if ($u = self::user((int)$p['user_id'])) {
                    self::send($event, $u, ['percent' => (string)(int)$p['percent'], 'cta_url' => self::link('/profile.html')], 'profile_reminder:' . $u['id']);
                }
                break;

            /* ---- payments ---- */
            case 'pay.thanks':
            case 'pay.refunded':
                self::handleDonation($event, (int)$p['donation_id']);
                break;

            /* ---- admin / system ---- */
            case 'admin.daily_summary':
                self::dailySummary($p);
                break;
            case 'admin.message':
                if ($u = self::user((int)$p['user_id'])) {
                    $msg = (string)$p['message'];
                    self::send($event, $u, [
                        'subject_text' => str_replace(["\r", "\n"], ' ', (string)$p['subject']),
                        'message_html' => nl2br(htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
                        'message_txt' => $msg, 'cta_url' => self::link('/index.html'),
                    ]);
                }
                break;
        }
    }

    /* ----------------------------------------------------------- handlers */

    private static function handleApplication(string $event, int $appId): void
    {
        $a = self::application($appId);
        if (!$a) return;
        if ($event === 'app.submitted_seeker' || $event === 'app.status_changed') {
            $u = self::user((int)$a['seeker_id']);
            if (!$u) return;
            $data = ['job_title' => $a['job_title'], 'company' => $a['company'], 'cta_url' => self::link('/applications.html')];
            if ($event === 'app.status_changed' || $event === 'app.submitted_seeker') {
                $status = (string)$a['status'];
                $data['status'] = EmailTemplate::word('status', $status, (string)$u['locale']);
                $notices = [
                    'en' => [
                        'pending' => 'Your application has been received and is waiting for the employer to review it.',
                        'reviewed' => 'The employer has reviewed your application. Further updates will be sent here.',
                        'accepted' => 'Congratulations! The employer has accepted your application. Please check your account for next steps.',
                        'rejected' => 'The employer has decided not to move forward with your application. You can continue applying for other opportunities.',
                    ],
                    'am' => [
                        'pending' => 'ማመልከቻዎ ደርሷል፤ አሠሪው እስኪገመግመው ድረስ በመጠባበቅ ላይ ነው።',
                        'reviewed' => 'አሠሪው ማመልከቻዎን ገምግሟል። ተጨማሪ ዝማኔዎችን በዚህ ኢሜይል ይቀበላሉ።',
                        'accepted' => 'እንኳን ደስ አለዎት! አሠሪው ማመልከቻዎን ተቀብሏል። ለቀጣይ እርምጃዎች መለያዎን ይመልከቱ።',
                        'rejected' => 'አሠሪው በዚህ ጊዜ ማመልከቻዎን ላለመቀጠል ወስኗል። ሌሎች የሥራ ዕድሎችን መፈለግ ይችላሉ።',
                    ],
                    'ti' => [
                        'pending' => 'ማመልከቻኻ ተቐቢሉ ኣሎ፤ ኣስራሕቲ ክሳብ ዝግምግምዎ ይጽበ።',
                        'reviewed' => 'ኣስራሕቲ ማመልከቻኻ ገምጊሞምዎ ኣለዉ። ተወሳኺ ሓበሬታ ብኢመይል ክትረክብ ኢኻ።',
                        'accepted' => 'እንቋዕ ሓጎሰካ! ኣስራሕቲ ማመልከቻኻ ተቐቢሎምዎ ኣለዉ። ንዝቕጽሉ ስጉምትታት ኣካውንትኻ ርአ።',
                        'rejected' => 'ኣስራሕቲ ምስ ማመልከቻኻ ንኸይቅጽሉ ወሲኖም። ካልኦት ዕድላት ስራሕ ክትደሊ ትኽእል ኢኻ።',
                    ],
                ];
                $locale = EmailTemplate::locale((string)$u['locale']);
                $data['status_message'] = $notices[$locale][$status] ?? $notices['en'][$status] ?? '';
            }
            self::send($event, $u, $data, $event === 'app.submitted_seeker' ? 'app_sub_s:' . $appId : null);
            return;
        }
        $u = self::user((int)$a['employer_id']);
        if ($u) {
            self::send($event, $u, ['applicant_name' => $a['seeker_name'], 'job_title' => $a['job_title'],
                'cta_url' => self::link('/employer/applicants.html?job=' . $a['job_id'])],
                $event === 'app.submitted_employer' ? 'app_sub_e:' . $appId : null);
        }
    }

    private static function jobClosed(int $jobId): void
    {
        $j = self::job($jobId);
        if (!$j) return;
        $s = db()->prepare("SELECT u.id FROM applications a JOIN users u ON u.id = a.user_id WHERE a.job_id = ? AND a.status IN ('pending','reviewed') AND u.suspended = 0");
        $s->execute([$jobId]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            if ($u = self::user((int)$uid)) {
                self::send('app.job_closed', $u, ['job_title' => $j['title'], 'company' => $j['company'], 'cta_url' => self::link('/index.html')], "job_closed:$jobId:$uid");
            }
        }
    }

    private static function handleJob(string $event, array $p): void
    {
        $j = self::job((int)$p['job_id']);
        if (!$j) return;
        $u = self::user((int)$j['employer_id']);
        if (!$u) return;
        $data = ['job_title' => $j['title'], 'cta_url' => self::link('/employer/my-jobs.html')];
        if ($event === 'job.approved') $data['cta_url'] = self::link('/job-details.html?id=' . $j['id']);
        if ($event === 'job.rejected') {
            $code = (string)($p['reason_code'] ?? '');
            $note = trim((string)($p['note'] ?? ''));
            $data['reason'] = $code !== ''
                ? trim(($code === 'other' ? '' : EmailTemplate::word('reject', $code, (string)$u['locale'])) . ($note !== '' ? ($code === 'other' ? '' : ': ') . $note : ''))
                : (trim((string)($p['reason'] ?? $j['rejection_reason'] ?? '')) ?: EmailTemplate::word('none', 'v', (string)$u['locale']));
            $data['cta_url'] = self::link('/employer/post-job.html?id=' . $j['id']);
        }
        if ($event === 'job.expiring_soon') {
            $data['deadline'] = (string)$j['deadline'];
            $data['cta_url'] = self::link('/employer/post-job.html?id=' . $j['id']);
        }
        self::send($event, $u, $data, $event === 'job.expiring_soon' ? 'expiring:' . $j['id'] : null);
    }

    /** Instant matches: every verified seeker on "instant" whose skills score >= threshold. */
    private static function fanoutMatches(int $jobId): void
    {
        $j = self::job($jobId);
        if (!$j || !Settings::get('enable_recommendations', '1')) return;
        $threshold = MatchService::threshold();
        $users = db()->query("SELECT id,name,email,locale,role,email_verified,email_bounced,suspended,notify_prefs,digest_frequency,skills,bio,created_at FROM users
            WHERE role='seeker' AND suspended=0 AND email_bounced=0 AND email_verified=1 AND digest_frequency='instant' AND ((skills IS NOT NULL AND skills <> '') OR (bio IS NOT NULL AND bio <> '')) LIMIT 5000")->fetchAll();
        $ins = db()->prepare('INSERT IGNORE INTO job_matches (job_id, user_id, score) VALUES (?,?,?)');
        foreach ($users as $u) {
            $m = MatchService::score($u['skills'], $j['title'], $j['description'], (string)$j['category'], (string)($u['bio'] ?? ''));
            if ($m['score'] < $threshold) continue;
            $ins->execute([$jobId, $u['id'], $m['score']]);
            if ($ins->rowCount() === 0) continue; // already notified
            self::send('job.new_match', $u, [
                'job_title' => $j['title'], 'company' => $j['company'], 'location' => $j['location'],
                'score' => (string)$m['score'], 'reason' => $m['reason'], 'cta_url' => self::link('/job-details.html?id=' . $jobId),
            ]);
        }
    }

    private static function digest(array $p): void
    {
        $u = self::user((int)$p['user_id']);
        $jobs = $p['jobs'] ?? [];
        if (!$u || !$jobs) return;
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px;">';
        $txt = [];
        foreach ($jobs as $j) {
            $url = self::link('/job-details.html?id=' . (int)$j['id']);
            $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= '<tr><td style="padding:10px 0;border-bottom:1px solid #e2e8f0;font-size:14px;line-height:1.5;color:#334155;">'
                . '<a href="' . $e($url) . '" style="color:#2563eb;font-weight:600;text-decoration:none;">' . $e($j['title']) . '</a><br>'
                . $e($j['company']) . ' · ' . $e($j['location']) . ' · ' . (int)$j['score'] . '%</td></tr>';
            $txt[] = "- {$j['title']} ({$j['company']}, {$j['location']}) {$j['score']}%\n  $url";
        }
        $html .= '</table>';
        self::send('job.weekly_digest', $u, ['count' => (string)count($jobs), 'items_html' => $html, 'items_txt' => implode("\n", $txt),
            'cta_url' => self::link('/index.html')], 'digest:' . ($p['period'] ?? date('o-\WW')) . ':' . $u['id']);
    }

    private static function handleDonation(string $event, int $id): void
    {
        $s = db()->prepare('SELECT * FROM donations WHERE id = ?');
        $s->execute([$id]);
        $d = $s->fetch();
        if (!$d) return;
        $u = $d['user_id'] ? self::user((int)$d['user_id']) : null;
        $email = $u['email'] ?? $d['donor_email'];
        if (!$email) return;
        $locale = $u['locale'] ?? Settings::get('default_language', 'en');
        $guest = ['id' => 0, 'name' => explode('@', (string)$email)[0], 'email' => $email, 'locale' => $locale, 'email_bounced' => 0, 'notify_prefs' => null];
        $user = $u ?: $guest;
        $user['locale'] = $locale;
        $data = [
            'amount' => CurrencyService::formatMinor((int)$d['amount'], (string)$d['currency'], (string)$locale),
            'receipt' => substr((string)$d['stripe_session_id'], -14), 'cta_url' => self::link('/index.html'),
        ];
        $dedupe = ($event === 'pay.thanks' ? 'pay_thanks:' : 'pay_refund:') . $id;
        if ($u) { self::send($event, $user, $data, $dedupe); return; }
        $data += ['prefs_url' => self::link('/index.html'), 'unsubscribe_url' => self::link('/unsubscribe.html'), 'name' => $guest['name']];
        EmailService::enqueue($event, (string)$email, $data, null, (string)$locale, $dedupe);
    }

    private static function dailySummary(array $p): void
    {
        $m = $p['metrics'] ?? [];
        $admins = db()->query("SELECT id,name,email,locale,role,email_bounced,notify_prefs FROM users WHERE role='superadmin' AND suspended=0")->fetchAll();
        foreach ($admins as $u) {
            $loc = (string)$u['locale'];
            $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px;">';
            $txt = [];
            foreach ($m as $k => $v) {
                $label = EmailTemplate::word('metric', (string)$k, $loc);
                $e = htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $html .= '<tr><td style="padding:8px 0;border-bottom:1px solid #e2e8f0;font-size:14px;color:#334155;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                    . '</td><td align="right" style="padding:8px 0;border-bottom:1px solid #e2e8f0;font-size:14px;font-weight:700;color:#0f172a;">' . $e . '</td></tr>';
                $txt[] = "$label: $v";
            }
            $html .= '</table>';
            self::send('admin.daily_summary', $u, ['date' => (string)($p['date'] ?? date('Y-m-d')), 'items_html' => $html,
                'items_txt' => implode("\n", $txt), 'cta_url' => self::link('/admin/index.html')], 'daily_summary:' . ($p['date'] ?? date('Y-m-d')) . ':' . $u['id']);
        }
    }
}
