<?php
declare(strict_types=1);

final class JobController
{
    private const TYPES = ['full-time', 'part-time', 'contract', 'internship', 'remote'];
    private const LEVELS = ['entry', 'mid', 'senior', 'lead'];
    private const COMPANY = "COALESCE(NULLIF(u.company_name,''), u.name)";

    public static function categories(): void
    {
        $json = Cache::remember('categories:all', 300, fn() =>
            json_encode(['data' => db()->query('SELECT id, name, icon FROM categories ORDER BY name')->fetchAll()], JSON_UNESCAPED_UNICODE));
        Response::sendPublic($json, 300);
    }

    private static function like(string $s): string
    {
        return '%' . addcslashes($s, '%_\\') . '%';
    }

    /* ---------------- list / count ---------------- */
    private const SORTS = ['newest', 'salary_desc', 'salary_asc', 'best_match', 'relevance'];

    /** @return list<int> positive ints from "1,2,3" */
    private static function intList(string $csv): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $csv)), fn($i) => $i > 0)));
    }

    /** @return list<string> values from "a,b" that are in $allowed */
    private static function enumList(string $csv, array $allowed): array
    {
        return array_values(array_intersect(array_map('trim', explode(',', $csv)), $allowed));
    }

    /**
     * Builds the shared WHERE for list() and count().
     * Salary filters are expressed in ?currency= (default: system default) — every job's salary is converted with
     * salary / rate[job currency] * rate[target], so a 70,000 ETB job matches a "$300-600" filter correctly.
     * @return array{0:string,1:array,2:string,3:string} where sql, params, from sql, target currency
     */
    private static function filterSql(array $q, bool $mine, ?array $user): array
    {
        $where = [];
        $params = [];
        if ($mine) {
            $where[] = 'j.employer_id = ?';
            $params[] = $user['id'];
            $st = trim((string)($q['status'] ?? ''));
            if (in_array($st, ['pending', 'rejected', 'active', 'closed', 'draft'], true)) { $where[] = 'j.status = ?'; $params[] = $st; }
        } else {
            $where[] = "j.status = 'active'";
            $where[] = '(j.deadline IS NULL OR j.deadline >= CURDATE())';
        }
        $text = trim((string)($q['q'] ?? ''));
        if ($text !== '') {
            $where[] = '(j.title LIKE ? OR j.description LIKE ? OR ' . self::COMPANY . ' LIKE ?)';
            $l = self::like($text);
            array_push($params, $l, $l, $l);
        }
        if ($cats = self::intList((string)($q['category'] ?? ''))) {
            $where[] = 'j.category_id IN (' . implode(',', array_fill(0, count($cats), '?')) . ')';
            array_push($params, ...$cats);
        }
        $loc = trim((string)($q['location'] ?? ''));
        if ($loc !== '') { $where[] = 'j.location LIKE ?'; $params[] = self::like($loc); }
        $types = self::enumList((string)($q['type'] ?? ''), self::TYPES);
        if (!empty($q['remote'])) $types = ['remote'];
        if ($types) { $where[] = 'j.job_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')'; array_push($params, ...$types); }
        if ($lv = self::enumList((string)($q['experience'] ?? ''), self::LEVELS)) {
            $where[] = 'j.experience_level IN (' . implode(',', array_fill(0, count($lv), '?')) . ')';
            array_push($params, ...$lv);
        }

        $cur = strtoupper((string)($q['currency'] ?? ''));
        if (!CurrencyService::exists($cur)) $cur = CurrencyService::defaultCode();
        $rate = CurrencyService::rate($cur);
        $min = max(0, (int)($q['min_salary'] ?? 0));
        $max = max(0, (int)($q['max_salary'] ?? 0));
        if ($min > 0) { $where[] = '(COALESCE(j.salary_max, j.salary_min, 0) / COALESCE(cur.exchange_rate_to_usd, 1) * ?) >= ?'; array_push($params, $rate, $min); }
        if ($max > 0) { $where[] = '(COALESCE(j.salary_min, j.salary_max, 0) / COALESCE(cur.exchange_rate_to_usd, 1) * ?) <= ?'; array_push($params, $rate, $max); }
        $days = (int)($q['days'] ?? 0);
        if ($days > 0) { $where[] = 'j.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'; $params[] = min($days, 365); }

        $from = 'FROM jobs j JOIN users u ON u.id = j.employer_id JOIN categories c ON c.id = j.category_id LEFT JOIN currencies cur ON cur.code = j.currency';
        if ($mine) $from .= ' LEFT JOIN (SELECT job_id, COUNT(*) AS n FROM applications GROUP BY job_id) ac ON ac.job_id = j.id';
        return ['WHERE ' . implode(' AND ', $where), $params, $from, $cur];
    }

    public static function list(): void
    {
        $mine = !empty($_GET['mine']);
        $user = $mine ? AuthMiddleware::require('employer') : null;
        [$page, $limit, $offset] = Response::paging(10);

        $sort = (string)($_GET['sort'] ?? 'newest');
        if ($sort === 'salary') $sort = 'salary_desc'; // legacy value
        if (!in_array($sort, self::SORTS, true)) $sort = 'newest';
        $text = trim((string)($_GET['q'] ?? ''));

        // best match is personal (uses the viewer's skills) -> never publicly cached
        $skills = [];
        if ($sort === 'best_match') {
            $viewer = $user ?? AuthMiddleware::optional();
            $skills = array_slice(array_keys(MatchService::skills($viewer['skills'] ?? '')), 0, 8);
            if (!$skills) $sort = 'newest';
        }

        $build = function () use ($mine, $user, $page, $limit, $offset, $sort, $text, $skills): array {
            [$w, $params, $from, $cur] = self::filterSql($_GET, $mine, $user);

            $cnt = db()->prepare("SELECT COUNT(*) $from $w");
            $cnt->execute($params);
            $total = (int)$cnt->fetchColumn();

            $orderParams = [];
            $salaryExpr = 'COALESCE(j.salary_max, j.salary_min, 0) / COALESCE(cur.exchange_rate_to_usd, 1)';
            if ($sort === 'salary_desc') {
                $order = "$salaryExpr DESC, j.created_at DESC";
            } elseif ($sort === 'salary_asc') {
                $order = "(j.salary_max IS NULL AND j.salary_min IS NULL), COALESCE(j.salary_min, j.salary_max, 0) / COALESCE(cur.exchange_rate_to_usd, 1) ASC, j.created_at DESC";
            } elseif ($sort === 'relevance' && $text !== '') {
                $order = '((j.title LIKE ?) * 3 + (j.description LIKE ?)) DESC, j.created_at DESC';
                $l = self::like($text);
                $orderParams = [$l, $l];
            } elseif ($sort === 'best_match') {
                $parts = [];
                foreach ($skills as $sk) { $parts[] = '((j.title LIKE ?) * 2 + (j.description LIKE ?))'; array_push($orderParams, self::like($sk), self::like($sk)); }
                $order = '(' . implode(' + ', $parts) . ') DESC, j.created_at DESC';
            } else {
                $order = 'j.created_at DESC, j.id DESC';
            }
            $extra = $mine ? ', COALESCE(ac.n, 0) AS applicants' : '';
            $stmt = db()->prepare(
                "SELECT j.id, j.title, j.description, j.location, j.salary_min, j.salary_max, j.currency, j.job_type,
                        j.experience_level, j.deadline, j.status, j.views, j.created_at, j.category_id, j.rejection_reason,
                        j.contact_method, j.whatsapp_number,
                        c.name AS category, c.icon AS category_icon,
                        u.id AS employer_id, " . self::COMPANY . " AS company, (u.avatar IS NOT NULL) AS has_logo $extra
                 $from $w ORDER BY $order LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
            );
            $stmt->execute(array_merge($params, $orderParams));
            $rows = $stmt->fetchAll();
            foreach ($rows as &$r) {
                $r['description'] = mb_substr($r['description'], 0, 220);
                $r['has_logo'] = (bool)$r['has_logo'];
            }
            return ['data' => $rows, 'page' => $page, 'limit' => $limit, 'total' => $total, 'hasMore' => $page * $limit < $total, 'currency' => $cur];
        };

        if ($mine || $sort === 'best_match') Response::json($build()); // user-specific: never cached

        $key = 'jobs:' . md5(json_encode([$_GET['q'] ?? '', $_GET['category'] ?? '', $_GET['location'] ?? '', $_GET['type'] ?? '', $_GET['experience'] ?? '',
            $_GET['min_salary'] ?? '', $_GET['max_salary'] ?? '', $_GET['currency'] ?? '', $_GET['remote'] ?? '', $_GET['days'] ?? '', $sort, $page, $limit]));
        $json = Cache::remember($key, 300, fn() => json_encode($build(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Response::sendPublic($json, 300);
    }

    /** GET /jobs/count — same filters as list(), returns only the number (powers "Show N results"). */
    public static function count(): void
    {
        [$w, $params, $from] = self::filterSql($_GET, false, null);
        $key = 'jobs:count:' . md5(json_encode($_GET));
        $json = Cache::remember($key, 60, function () use ($w, $params, $from) {
            $c = db()->prepare("SELECT COUNT(*) $from $w");
            $c->execute($params);
            return json_encode(['count' => (int)$c->fetchColumn()]);
        });
        Response::sendPublic($json, 60);
    }

    /* ---------------- details ---------------- */
    public static function show(int $id): void
    {
        $stmt = db()->prepare(
            'SELECT j.*, c.name AS category, c.icon AS category_icon, u.id AS employer_id,
                    ' . self::COMPANY . ' AS company, u.company_description, u.website, (u.avatar IS NOT NULL) AS has_logo
             FROM jobs j JOIN users u ON u.id = j.employer_id JOIN categories c ON c.id = j.category_id
             WHERE j.id = ?'
        );
        $stmt->execute([$id]);
        $job = $stmt->fetch();
        if (!$job) Response::error('Job not found', 404);

        $user = AuthMiddleware::optional();
        $isStaff = $user && (in_array($user['role'], AuthMiddleware::ADMIN_ROLES, true) || (int)$user['id'] === (int)$job['employer_id']);
        if ($job['status'] !== 'active' && !$isStaff) Response::error('Job not found', 404);

        $job['has_logo'] = (bool)$job['has_logo'];
        $job['saved'] = false;
        $job['applied'] = false;
        if ($user && $user['role'] === 'seeker') {
            $s = db()->prepare('SELECT 1 FROM saved_jobs WHERE user_id = ? AND job_id = ?');
            $s->execute([$user['id'], $id]);
            $job['saved'] = (bool)$s->fetchColumn();
            $a = db()->prepare('SELECT 1 FROM applications WHERE user_id = ? AND job_id = ?');
            $a->execute([$user['id'], $id]);
            $job['applied'] = (bool)$a->fetchColumn();
        }
        Response::json(['data' => $job]);
    }

    /** POST /jobs/{id}/view — counted once per user (or IP) per 30 minutes; the owner's own views are ignored. */
    public static function view(int $id): void
    {
        $j = db()->prepare("SELECT employer_id FROM jobs WHERE id = ? AND status = 'active'");
        $j->execute([$id]);
        $job = $j->fetch();
        if (!$job) Response::error('Job not found', 404);

        $user = AuthMiddleware::optional();
        if ($user && (int)$user['id'] === (int)$job['employer_id']) Response::json(['counted' => false]);

        if ($user) {
            $dup = db()->prepare('SELECT 1 FROM job_views WHERE job_id = ? AND user_id = ? AND created_at > (NOW() - INTERVAL 30 MINUTE) LIMIT 1');
            $dup->execute([$id, $user['id']]);
        } else {
            $dup = db()->prepare('SELECT 1 FROM job_views WHERE job_id = ? AND user_id IS NULL AND ip = ? AND created_at > (NOW() - INTERVAL 30 MINUTE) LIMIT 1');
            $dup->execute([$id, Response::clientIp()]);
        }
        if ($dup->fetchColumn()) Response::json(['counted' => false]);

        db()->prepare('INSERT INTO job_views (job_id, user_id, ip) VALUES (?,?,?)')->execute([$id, $user['id'] ?? null, Response::clientIp()]);
        db()->prepare('UPDATE jobs SET views = views + 1 WHERE id = ?')->execute([$id]);
        Response::json(['counted' => true]);
    }

    /* ---------------- create / update / delete ---------------- */
    private static function validated(array $in): array
    {
        Validator::make($in)
            ->required('title', 'description', 'category_id', 'location')
            ->max('title', 190)->max('location', 150)
            ->integer('category_id', 1)->integer('salary_min', 0)->integer('salary_max', 0)
            ->in('job_type', self::TYPES)->in('experience_level', self::LEVELS)
            ->in('status', ['draft', 'pending', 'active', 'closed'])->date('deadline')
            ->validate();
        $currency = strtoupper(trim((string)($in['currency'] ?? '')));
        if ($currency === '') $currency = CurrencyService::defaultCode();
        if (!CurrencyService::exists($currency)) Response::error('Unknown or inactive currency', 422);

        $min = ($in['salary_min'] ?? '') !== '' ? (int)$in['salary_min'] : null;
        $max = ($in['salary_max'] ?? '') !== '' ? (int)$in['salary_max'] : null;
        if ($min !== null && $max !== null && $min > $max) Response::error('salary_min cannot exceed salary_max', 422);

        $cat = db()->prepare('SELECT 1 FROM categories WHERE id = ?');
        $cat->execute([(int)$in['category_id']]);
        if (!$cat->fetchColumn()) Response::error('Unknown category', 422);

        // JOB LINKS now supports direct WhatsApp contact only for job seekers.
        $contactMethod = 'whatsapp';
        // Normalize phone punctuation, international 00 prefix, and South Sudan local format.
        $whatsapp = preg_replace('/\D+/', '', (string)($in['whatsapp_number'] ?? ''));
        if (str_starts_with($whatsapp, '00')) $whatsapp = substr($whatsapp, 2);
        if (strlen($whatsapp) === 13 && str_starts_with($whatsapp, '2110')) {
            $whatsapp = '211' . substr($whatsapp, 4);
        } elseif (strlen($whatsapp) === 10 && str_starts_with($whatsapp, '0')) {
            $whatsapp = '211' . substr($whatsapp, 1);
        } elseif (strlen($whatsapp) === 9 && str_starts_with($whatsapp, '9')) {
            $whatsapp = '211' . $whatsapp;
        }
        if (strlen($whatsapp) < 7 || strlen($whatsapp) > 15) {
                Response::error('Enter a valid WhatsApp number (7–15 digits). South Sudan examples: +211 912 345 678 or 0912 345 678.', 422);
        }

        return [
            trim($in['title']), trim($in['description']), (int)$in['category_id'], trim($in['location']),
            $min, $max, $in['job_type'] ?? 'full-time', $in['experience_level'] ?? 'entry',
            ($in['deadline'] ?? '') !== '' ? $in['deadline'] : null, $currency, $contactMethod, $whatsapp,
        ];
    }

    /**
     * Employers pick draft / publish / close. Publishing never self-approves:
     * the job goes to 'pending' (or stays 'active' if it already was) unless auto_approve is on.
     */
    private static function resolveStatus(string $requested, ?string $current): string
    {
        return match ($requested) {
            'draft' => 'draft',
            'closed' => 'closed',
            default => $current === 'active' ? 'active' : (Settings::get('auto_approve', '0') === '1' ? 'active' : 'pending'),
        };
    }

    public static function create(): void
    {
        $user = AuthMiddleware::require('employer');
        $in = Response::input();
        $v = self::validated($in);

        $max = (int)Settings::get('max_jobs_per_employer', '50');
        $c = db()->prepare("SELECT COUNT(*) FROM jobs WHERE employer_id = ? AND status <> 'closed'");
        $c->execute([$user['id']]);
        if ((int)$c->fetchColumn() >= $max) Response::error("You can have at most $max open jobs", 403);

        $status = self::resolveStatus((string)($in['status'] ?? 'pending'), null);
        db()->prepare(
            'INSERT INTO jobs (employer_id, title, description, category_id, location, salary_min, salary_max,
                               job_type, experience_level, deadline, currency, contact_method, whatsapp_number, status)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute(array_merge([$user['id']], $v, [$status]));
        $id = (int)db()->lastInsertId();

        if ($status === 'pending') Notifier::pushAdmins('job_pending', ['job_id' => $id, 'title' => $v[0]]);
        Cache::flush('jobs');
        if ($status === 'active') EventBus::emit('job.new_match', ['job_id' => $id]);
        Response::json(['id' => $id, 'status' => $status, 'message' => 'Job created'], 201);
    }

    private static function owned(int $id, array $user): array
    {
        $s = db()->prepare('SELECT employer_id, status, title FROM jobs WHERE id = ?');
        $s->execute([$id]);
        $row = $s->fetch();
        if (!$row) Response::error('Job not found', 404);
        if ((int)$row['employer_id'] !== (int)$user['id']) Response::error('You can only modify your own jobs', 403);
        return $row;
    }

    public static function update(int $id): void
    {
        $user = AuthMiddleware::require('employer');
        $cur = self::owned($id, $user);
        $in = Response::input();
        $v = self::validated($in);
        $status = self::resolveStatus((string)($in['status'] ?? $cur['status']), $cur['status']);

        db()->prepare(
            'UPDATE jobs SET title=?, description=?, category_id=?, location=?, salary_min=?, salary_max=?,
                             job_type=?, experience_level=?, deadline=?, currency=?, contact_method=?, whatsapp_number=?,
                             status=?, rejection_reason=IF(? = "pending", NULL, rejection_reason), expiring_notified=0 WHERE id=?'
        )->execute(array_merge($v, [$status, $status, $id]));

        if ($status === 'pending' && $cur['status'] !== 'pending') Notifier::pushAdmins('job_pending', ['job_id' => $id, 'title' => $v[0]]);
        Cache::flush('jobs');
        if ($status === 'active' && $cur['status'] !== 'active') EventBus::emit('job.new_match', ['job_id' => $id]);
        if ($status === 'closed' && $cur['status'] !== 'closed') EventBus::emit('app.job_closed', ['job_id' => $id]);
        Response::json(['message' => 'Job updated', 'status' => $status]);
    }

    public static function delete(int $id): void
    {
        $user = AuthMiddleware::require('employer');
        self::owned($id, $user);
        db()->prepare('DELETE FROM jobs WHERE id = ?')->execute([$id]);
        Cache::flush('jobs');
        Response::json(['message' => 'Job deleted']);
    }

    /* ---------------- saved jobs ---------------- */
    public static function save(int $id): void
    {
        $user = AuthMiddleware::require('seeker');
        $s = db()->prepare("SELECT 1 FROM jobs WHERE id = ? AND status = 'active'");
        $s->execute([$id]);
        if (!$s->fetchColumn()) Response::error('Job not found', 404);
        db()->prepare('INSERT IGNORE INTO saved_jobs (user_id, job_id) VALUES (?,?)')->execute([$user['id'], $id]);
        Response::json(['message' => 'Job saved'], 201);
    }

    public static function unsave(int $id): void
    {
        $user = AuthMiddleware::require('seeker');
        db()->prepare('DELETE FROM saved_jobs WHERE user_id = ? AND job_id = ?')->execute([$user['id'], $id]);
        Response::json(['message' => 'Job removed from saved']);
    }

    public static function saved(): void
    {
        $user = AuthMiddleware::require('seeker');

        if (!empty($_GET['ids'])) { // lightweight: just the ids, used to mark stars in the feed
            $s = db()->prepare('SELECT job_id FROM saved_jobs WHERE user_id = ?');
            $s->execute([$user['id']]);
            Response::json(['data' => array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN))]);
        }

        [$page, $limit, $offset] = Response::paging(20);
        $cnt = db()->prepare('SELECT COUNT(*) FROM saved_jobs WHERE user_id = ?');
        $cnt->execute([$user['id']]);
        $total = (int)$cnt->fetchColumn();

        $sort = (string)($_GET['sort'] ?? 'newest');
        $salary = 'COALESCE(j.salary_max, j.salary_min, 0) / COALESCE(cur.exchange_rate_to_usd, 1)';
        $order = match ($sort) {
            'salary_desc' => "$salary DESC, s.id DESC",
            'salary_asc' => "(j.salary_max IS NULL AND j.salary_min IS NULL), COALESCE(j.salary_min, j.salary_max, 0) / COALESCE(cur.exchange_rate_to_usd, 1) ASC, s.id DESC",
            default => 's.id DESC',
        };
        $stmt = db()->prepare(
            "SELECT j.id, j.title, j.location, j.salary_min, j.salary_max, j.currency, j.job_type, j.status,
                    j.deadline, j.contact_method, j.whatsapp_number, c.name AS category, c.icon AS category_icon, " . self::COMPANY . " AS company
             FROM saved_jobs s JOIN jobs j ON j.id = s.job_id
             JOIN users u ON u.id = j.employer_id JOIN categories c ON c.id = j.category_id
             LEFT JOIN currencies cur ON cur.code = j.currency
             WHERE s.user_id = ? ORDER BY $order LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute([$user['id']]);
        Response::paginated($stmt->fetchAll(), $page, $limit, $total);
    }

    /* ---------------- recommendations / recently viewed ---------------- */
    /** Rank eligible jobs using explicit skills plus the seeker's profile description. */
    public static function recommendations(): void
    {
        $user = AuthMiddleware::require('seeker');
        if (Settings::get('enable_recommendations', '1') !== '1') Response::json(['data' => [], 'reason' => 'disabled']);
        $stmt = db()->prepare(
            "SELECT j.id, j.title, j.description, j.location, j.salary_min, j.salary_max, j.currency, j.job_type, j.experience_level, j.created_at,
                    c.name AS category, c.icon AS category_icon, " . self::COMPANY . " AS company
             FROM jobs j JOIN users u ON u.id = j.employer_id JOIN categories c ON c.id = j.category_id
             WHERE j.status = 'active' AND (j.deadline IS NULL OR j.deadline >= CURDATE())
               AND j.id NOT IN (SELECT job_id FROM applications WHERE user_id = ?)
             ORDER BY j.created_at DESC LIMIT 300"
        );
        $stmt->execute([$user['id']]);
        $profileContext = (string)($user['bio'] ?? '');
        $items = [];
        foreach ($stmt->fetchAll() as $job) {
            $m = MatchService::score((string)($user['skills'] ?? ''), $job['title'], $job['description'], (string)$job['category'], $profileContext);
            if ($m['score'] < 1) continue;
            unset($job['description']);
            $job['match_score'] = $m['score'];
            $job['match_reason'] = $m['reason'];
            $items[] = $job;
        }
        usort($items, fn($a, $b) => ($b['match_score'] <=> $a['match_score']) ?: (strtotime((string)$b['created_at']) <=> strtotime((string)$a['created_at'])));
        Response::json(['data' => array_slice($items, 0, 6)]);
    }

    public static function recent(): void
    {
        $user = AuthMiddleware::require();
        $stmt = db()->prepare(
            "SELECT j.id, j.title, j.location, j.job_type, j.salary_min, j.salary_max, j.currency, j.status,
                    c.icon AS category_icon, " . self::COMPANY . " AS company, v.seen
             FROM (SELECT job_id, MAX(created_at) AS seen FROM job_views WHERE user_id = ? GROUP BY job_id ORDER BY seen DESC LIMIT 10) v
             JOIN jobs j ON j.id = v.job_id JOIN users u ON u.id = j.employer_id JOIN categories c ON c.id = j.category_id
             ORDER BY v.seen DESC"
        );
        $stmt->execute([$user['id']]);
        Response::json(['data' => $stmt->fetchAll()]);
    }

    /* ---------------- search suggestions ---------------- */
    public static function suggest(): void
    {
        $q = trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($q) < 2) Response::sendPublic(json_encode(['data' => []]), 60);

        $json = Cache::remember('suggest:' . md5(mb_strtolower($q)), 300, function () use ($q) {
            $l = self::like($q);
            $t = db()->prepare("SELECT DISTINCT title AS text FROM jobs WHERE status = 'active' AND title LIKE ? ORDER BY title LIMIT 5");
            $t->execute([$l]);
            $c = db()->prepare(
                "SELECT DISTINCT " . self::COMPANY . " AS text FROM users u JOIN jobs j ON j.employer_id = u.id
                 WHERE j.status = 'active' AND " . self::COMPANY . " LIKE ? ORDER BY text LIMIT 3"
            );
            $c->execute([$l]);
            $out = [];
            foreach ($t->fetchAll() as $r) $out[] = ['type' => 'job', 'text' => $r['text']];
            foreach ($c->fetchAll() as $r) $out[] = ['type' => 'company', 'text' => $r['text']];
            return json_encode(['data' => $out], JSON_UNESCAPED_UNICODE);
        });
        Response::sendPublic($json, 60);
    }
}
