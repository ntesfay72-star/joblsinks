<?php
declare(strict_types=1);

final class FeedbackController
{
    public static function create(): void
    {
        $in = Response::input();
        Validator::make($in)->required('message')->min('message', 5)->max('message', 2000)->max('email', 190)->email('email')
            ->integer('rating', 1, 5)->validate();
        $user = AuthMiddleware::optional();
        db()->prepare('INSERT INTO feedback (user_id, email, rating, message) VALUES (?,?,?,?)')->execute([
            $user['id'] ?? null,
            ($in['email'] ?? '') !== '' ? trim($in['email']) : ($user['email'] ?? null),
            ($in['rating'] ?? '') !== '' ? (int)$in['rating'] : null,
            trim($in['message']),
        ]);
        Response::json(['message' => 'Thank you for your feedback'], 201);
    }

    public static function adminList(): void
    {
        AdminMiddleware::require('admin');
        [$page, $limit, $offset] = Response::paging(20);
        $total = (int)db()->query('SELECT COUNT(*) FROM feedback')->fetchColumn();
        $stmt = db()->prepare(
            'SELECT f.id, f.rating, f.message, f.email, f.created_at, u.name AS user_name
             FROM feedback f LEFT JOIN users u ON u.id = f.user_id ORDER BY f.id DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
        );
        $stmt->execute();
        Response::paginated($stmt->fetchAll(), $page, $limit, $total);
    }
}
