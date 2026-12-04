<?php
declare(strict_types=1);

final class AuditLog
{
    /** True once any explicit entry was written during this request (see AdminMiddleware). */
    public static bool $logged = false;

    public static function write(?int $adminId, string $action, ?string $targetType = null, ?int $targetId = null, array $meta = []): void
    {
        self::$logged = true;
        try {
            db()->prepare('INSERT INTO audit_logs (admin_id, action, target_type, target_id, meta, ip) VALUES (?,?,?,?,?,?)')
                ->execute([
                    $adminId, $action, $targetType, $targetId,
                    $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                    Response::clientIp(),
                ]);
        } catch (\Throwable $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }
}
