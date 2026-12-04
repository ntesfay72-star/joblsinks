<?php
declare(strict_types=1);

final class ApplicationController
{
    private const STATUSES = ['pending', 'reviewed', 'accepted', 'rejected'];

    public static function apply(int $jobId): void
    {
        $user = AuthMiddleware::require('seeker');
        if (Settings::get('require_email_verification', '1') === '1' && (int)$user['email_verified'] !== 1) {
            Response::error('Please verify your email address before applying', 403, ['code' => 'email_not_verified']);
        }

        $j = db()->prepare('SELECT id, title, status, deadline, employer_id FROM jobs WHERE id = ?');
        $j->execute([$jobId]);
        $job = $j->fetch();
        if (!$job || $job['status'] !== 'active') Response::error('Job not found or no longer accepting applications', 404);
        if ($job['deadline'] && $job['deadline'] < date('Y-m-d')) Response::error('The application deadline has passed', 400);

        $dup = db()->prepare('SELECT id, status FROM applications WHERE job_id = ? AND user_id = ?');
        $dup->execute([$jobId, $user['id']]);
        $existing = $dup->fetch();
        if ($existing && $existing['status'] !== 'withdrawn') Response::error('You have already applied to this job', 409);

        $cover = trim((string)($_POST['cover_letter'] ?? ''));
        if (mb_strlen($cover) > 5000) Response::error('Cover letter is too long', 422);

        $file = $_FILES['resume'] ?? null;
        if ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
            Validator::resumeFile($file);
            $path = Validator::storeResume($file);
        } elseif (!empty($user['resume'])) {
            $path = $user['resume']; // fall back to the profile resume
        } else {
            Response::error('Resume file is required', 422);
        }

        $pdo = db();
        if ($existing) { // re-applying after a withdrawal reuses the row (unique job/user)
            $id = (int)$existing['id'];
            $pdo->prepare("UPDATE applications SET status='pending', resume_path=?, cover_letter=?, applied_at=NOW() WHERE id=?")
                ->execute([$path, $cover !== '' ? $cover : null, $id]);
        } else {
            $pdo->prepare('INSERT INTO applications (job_id, user_id, resume_path, cover_letter) VALUES (?,?,?,?)')
                ->execute([$jobId, $user['id'], $path, $cover !== '' ? $cover : null]);
            $id = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO application_history (application_id, status) VALUES (?, 'pending')")->execute([$id]);

        Notifier::push((int)$job['employer_id'], 'application_new', ['job_id' => $jobId, 'title' => $job['title'], 'name' => $user['name']]);
        EventBus::emit('app.status_changed', ['application_id' => $id]);
        EventBus::emit('app.submitted_employer', ['application_id' => $id]);
        Response::json(['id' => $id, 'message' => 'Application submitted'], 201);
    }

    /** Seeker's applications, each with its status timeline (single extra query, no N+1). */
    public static function mine(): void
    {
        $user = AuthMiddleware::require('seeker');
        [$page, $limit, $offset] = Response::paging(20);

        $status = (string)($_GET['status'] ?? '');
        $status = in_array($status, [...self::STATUSES, 'withdrawn'], true) ? $status : '';
        $cond = 'a.user_id = ?' . ($status !== '' ? ' AND a.status = ?' : '');
        $args = $status !== '' ? [$user['id'], $status] : [$user['id']];

        $cnt = db()->prepare("SELECT COUNT(*) FROM applications a WHERE $cond");
        $cnt->execute($args);
        $total = (int)$cnt->fetchColumn();

        $stmt = db()->prepare(
            "SELECT a.id, a.job_id, a.status, a.applied_at, j.title, j.location,
                    COALESCE(NULLIF(u.company_name,''), u.name) AS company
             FROM applications a JOIN jobs j ON j.id = a.job_id JOIN users u ON u.id = j.employer_id
             WHERE $cond ORDER BY a.applied_at DESC, a.id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute($args);
        $rows = $stmt->fetchAll();

        if ($rows) {
            $ids = array_column($rows, 'id');
            $in = implode(',', array_fill(0, count($ids), '?'));
            $h = db()->prepare("SELECT application_id, status, changed_at FROM application_history WHERE application_id IN ($in) ORDER BY changed_at, id");
            $h->execute($ids);
            $by = [];
            foreach ($h->fetchAll() as $r) $by[$r['application_id']][] = ['status' => $r['status'], 'at' => $r['changed_at']];
            foreach ($rows as &$r) $r['history'] = $by[$r['id']] ?? [['status' => $r['status'], 'at' => $r['applied_at']]];
        }
        Response::paginated($rows, $page, $limit, $total);
    }

    /** Applicants for one job. ?all=1 returns up to 500 (used by the Kanban board). */
    public static function forJob(int $jobId): void
    {
        $user = AuthMiddleware::require('employer');
        $j = db()->prepare('SELECT id, title, employer_id FROM jobs WHERE id = ?');
        $j->execute([$jobId]);
        $job = $j->fetch();
        if (!$job) Response::error('Job not found', 404);
        if ((int)$job['employer_id'] !== (int)$user['id']) Response::error('Forbidden', 403);

        if (!empty($_GET['all'])) { $page = 1; $limit = 500; $offset = 0; }
        else [$page, $limit, $offset] = Response::paging(20);

        $cnt = db()->prepare("SELECT COUNT(*) FROM applications WHERE job_id = ? AND status <> 'withdrawn'");
        $cnt->execute([$jobId]);
        $total = (int)$cnt->fetchColumn();

        $stmt = db()->prepare(
            'SELECT a.id, a.status, a.cover_letter, a.applied_at, u.id AS user_id, u.name, u.email, u.phone, u.skills,
                    (u.avatar IS NOT NULL) AS has_avatar
             FROM applications a JOIN users u ON u.id = a.user_id
             WHERE a.job_id = ? AND a.status <> \'withdrawn\' ORDER BY a.applied_at DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute([$jobId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) $r['has_avatar'] = (bool)$r['has_avatar'];
        Response::paginated($rows, $page, $limit, $total, ['job' => ['id' => $job['id'], 'title' => $job['title']]]);
    }

    /** Applies a status change, writes history and notifies the applicant. Returns false if not found/unchanged. */
    private static function change(int $id, string $status, array $employer): bool
    {
        $s = db()->prepare(
            'SELECT a.id, a.status, a.user_id, j.id AS job_id, j.title FROM applications a
             JOIN jobs j ON j.id = a.job_id WHERE a.id = ? AND j.employer_id = ?'
        );
        $s->execute([$id, $employer['id']]);
        $a = $s->fetch();
        if (!$a || $a['status'] === $status) return false;

        db()->prepare('UPDATE applications SET status = ? WHERE id = ?')->execute([$status, $id]);
        db()->prepare('INSERT INTO application_history (application_id, status) VALUES (?, ?)')->execute([$id, $status]);
        Notifier::push((int)$a['user_id'], 'application_status', ['job_id' => (int)$a['job_id'], 'title' => $a['title'], 'status' => $status]);
        EventBus::emit('app.status_changed', ['application_id' => $id]);
        return true;
    }

    public static function updateStatus(int $id): void
    {
        $user = AuthMiddleware::require('employer');
        $in = Response::input();
        Validator::make($in)->required('status')->in('status', self::STATUSES)->validate();

        $ok = self::change($id, $in['status'], $user);
        if (!$ok) {
            $e = db()->prepare('SELECT 1 FROM applications a JOIN jobs j ON j.id = a.job_id WHERE a.id = ? AND j.employer_id = ?');
            $e->execute([$id, $user['id']]);
            if (!$e->fetchColumn()) Response::error('Application not found', 404);
        }
        Response::json(['message' => 'Status updated']);
    }

    /** PATCH /applications/bulk { ids: [..], status } */
    public static function bulk(): void
    {
        $user = AuthMiddleware::require('employer');
        $in = Response::input();
        Validator::make($in)->required('status')->in('status', self::STATUSES)->validate();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])), fn($i) => $i > 0)));
        if (!$ids || count($ids) > 100) Response::error('Provide between 1 and 100 application ids', 422);

        $n = 0;
        foreach ($ids as $id) if (self::change($id, $in['status'], $user)) $n++;
        Response::json(['updated' => $n, 'message' => 'Status updated']);
    }

    /** POST /applications/{id}/withdraw — seeker withdraws a pending/reviewed application. */
    public static function withdraw(int $id): void
    {
        $user = AuthMiddleware::require('seeker');
        $s = db()->prepare('SELECT a.id, a.status, j.id AS job_id, j.title, j.employer_id FROM applications a JOIN jobs j ON j.id = a.job_id WHERE a.id = ? AND a.user_id = ?');
        $s->execute([$id, $user['id']]);
        $a = $s->fetch();
        if (!$a) Response::error('Application not found', 404);
        if (!in_array($a['status'], ['pending', 'reviewed'], true)) Response::error('This application can no longer be withdrawn', 409);

        db()->prepare("UPDATE applications SET status='withdrawn' WHERE id = ?")->execute([$id]);
        db()->prepare("INSERT INTO application_history (application_id, status) VALUES (?, 'withdrawn')")->execute([$id]);
        Notifier::push((int)$a['employer_id'], 'application_withdrawn', ['job_id' => (int)$a['job_id'], 'title' => $a['title'], 'name' => $user['name']]);
        EventBus::emit('app.withdrawn', ['application_id' => $id]);
        Response::json(['message' => 'Application withdrawn']);
    }

    /** Employer downloads an applicant's resume (uploads dir is not web-accessible). */
    public static function resume(int $id): void
    {
        $user = AuthMiddleware::require('employer');
        $stmt = db()->prepare('SELECT a.resume_path FROM applications a JOIN jobs j ON j.id = a.job_id WHERE a.id = ? AND j.employer_id = ?');
        $stmt->execute([$id, $user['id']]);
        $row = $stmt->fetch();
        if (!$row) Response::error('Not found', 404);
        ProfileController::streamFile($row['resume_path']);
    }
}
