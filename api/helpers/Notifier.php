<?php
declare(strict_types=1);

/** Creates in-app notifications for a user. */
final class Notifier
{
    /** In-app (bell) notification only. Emails go through EventBus -> NotificationService -> EmailService. */
    public static function push(int $userId, string $type, array $data = []): void
    {
        try {
            db()->prepare('INSERT INTO notifications (user_id, type, data) VALUES (?,?,?)')
                ->execute([$userId, $type, json_encode($data, JSON_UNESCAPED_UNICODE)]);
        } catch (\Throwable $e) {
            error_log('Notifier failed: ' . $e->getMessage()); // never break the main request
        }
    }

    /** Notify every admin / super admin (e.g. a job is waiting for moderation). */
    public static function pushAdmins(string $type, array $data = []): void
    {
        try {
            db()->prepare("INSERT INTO notifications (user_id, type, data)
                           SELECT id, ?, ? FROM users WHERE role IN ('admin','superadmin') AND suspended = 0")
                ->execute([$type, json_encode($data, JSON_UNESCAPED_UNICODE)]);
        } catch (\Throwable $e) {
            error_log('Notifier admins failed: ' . $e->getMessage());
        }
    }
}
