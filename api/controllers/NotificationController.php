<?php
declare(strict_types=1);

final class NotificationController
{
    /** GET /notifications?page&limit  → paginated list + unread count (the bell polls this every 60 s). */
    public static function list(): void
    {
        $user = AuthMiddleware::require();
        [$page, $limit, $offset] = Response::paging(15);

        $c = db()->prepare('SELECT COUNT(*) AS total, SUM(read_at IS NULL) AS unread FROM notifications WHERE user_id = ?');
        $c->execute([$user['id']]);
        $counts = $c->fetch();

        $stmt = db()->prepare(
            'SELECT id, type, data, read_at, created_at FROM notifications WHERE user_id = ?
             ORDER BY id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute([$user['id']]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) $r['data'] = $r['data'] ? json_decode($r['data'], true) : new stdClass();

        Response::paginated($rows, $page, $limit, (int)$counts['total'], ['unread' => (int)$counts['unread']]);
    }

    public static function read(int $id): void
    {
        $user = AuthMiddleware::require();
        db()->prepare('UPDATE notifications SET read_at = NOW() WHERE id = ? AND user_id = ? AND read_at IS NULL')->execute([$id, $user['id']]);
        Response::json(['message' => 'ok']);
    }

    public static function readAll(): void
    {
        $user = AuthMiddleware::require();
        db()->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL')->execute([$user['id']]);
        Response::json(['message' => 'ok']);
    }
}
