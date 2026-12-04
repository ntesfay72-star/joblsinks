<?php
declare(strict_types=1);

final class ReportController
{
    /** POST /jobs/{id}/report { reason, details } — one report per user per job. */
    public static function create(int $jobId): void
    {
        $user = AuthMiddleware::require();
        $in = Response::input();
        Validator::make($in)->required('reason')->in('reason', ['spam', 'scam', 'inappropriate', 'duplicate', 'other'])->max('details', 1000)->validate();

        $j = db()->prepare('SELECT 1 FROM jobs WHERE id = ?');
        $j->execute([$jobId]);
        if (!$j->fetchColumn()) Response::error('Job not found', 404);

        $d = db()->prepare('SELECT 1 FROM job_reports WHERE job_id = ? AND user_id = ?');
        $d->execute([$jobId, $user['id']]);
        if ($d->fetchColumn()) Response::error('You have already reported this job', 409);

        db()->prepare('INSERT INTO job_reports (job_id, user_id, reason, details) VALUES (?,?,?,?)')
            ->execute([$jobId, $user['id'], $in['reason'], ($in['details'] ?? '') !== '' ? trim($in['details']) : null]);
        Response::json(['message' => 'Report submitted'], 201);
    }

    public static function adminList(): void
    {
        AdminMiddleware::require('admin');
        [$page, $limit, $offset] = Response::paging(20);
        $status = in_array($_GET['status'] ?? '', ['open', 'resolved', 'dismissed'], true) ? $_GET['status'] : 'open';

        $c = db()->prepare('SELECT COUNT(*) FROM job_reports WHERE status = ?');
        $c->execute([$status]);
        $total = (int)$c->fetchColumn();

        $stmt = db()->prepare(
            'SELECT r.id, r.job_id, r.reason, r.details, r.status, r.created_at, j.title AS job_title, j.status AS job_status,
                    u.name AS reporter
             FROM job_reports r JOIN jobs j ON j.id = r.job_id JOIN users u ON u.id = r.user_id
             WHERE r.status = ? ORDER BY r.id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute([$status]);
        Response::paginated($stmt->fetchAll(), $page, $limit, $total);
    }

    /** PATCH /admin/reports/{id} { status: resolved|dismissed, reject_job?: bool } */
    public static function adminUpdate(int $id): void
    {
        $admin = AdminMiddleware::require('admin');
        $in = Response::input();
        Validator::make($in)->required('status')->in('status', ['resolved', 'dismissed'])->validate();

        $s = db()->prepare('SELECT id, job_id FROM job_reports WHERE id = ?');
        $s->execute([$id]);
        $r = $s->fetch();
        if (!$r) Response::error('Report not found', 404);

        db()->prepare('UPDATE job_reports SET status = ? WHERE id = ?')->execute([$in['status'], $id]);
        if (!empty($in['reject_job'])) {
            db()->prepare("UPDATE jobs SET status = 'rejected' WHERE id = ?")->execute([$r['job_id']]);
            Cache::flush('jobs');
        }
        AuditLog::write((int)$admin['id'], 'report.' . $in['status'], 'job', (int)$r['job_id'], ['report_id' => $id, 'job_rejected' => !empty($in['reject_job'])]);
        Response::json(['message' => 'Report updated']);
    }
}
