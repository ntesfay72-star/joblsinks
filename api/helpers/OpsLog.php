<?php
declare(strict_types=1);

/** Operational logging: PHP errors (error_logs table) and cron heartbeat (cron_runs table). Never throws. */
final class OpsLog
{
    public static function error(string $message, string $context = ''): void
    {
        try {
            db()->prepare('INSERT INTO error_logs (level, message, context, url) VALUES (?,?,?,?)')
                ->execute(['error', mb_substr($message, 0, 5000), $context !== '' ? mb_substr($context, 0, 5000) : null,
                    mb_substr((string)($_SERVER['REQUEST_URI'] ?? php_sapi_name()), 0, 255)]);
        } catch (\Throwable $e) {
            error_log('OpsLog::error failed: ' . $e->getMessage());
        }
    }

    public static function cron(string $name, string $status, int $ms, string $message = ''): void
    {
        try {
            db()->prepare('INSERT INTO cron_runs (name, last_run_at, duration_ms, status, message) VALUES (?, NOW(), ?, ?, ?) ON CONFLICT (name) DO UPDATE SET last_run_at = EXCLUDED.last_run_at, duration_ms = EXCLUDED.duration_ms, status = EXCLUDED.status, message = EXCLUDED.message')
                ->execute([$name, $ms, $status, mb_substr($message, 0, 255)]);
        } catch (\Throwable $e) {
            error_log('OpsLog::cron failed: ' . $e->getMessage());
        }
    }
}
