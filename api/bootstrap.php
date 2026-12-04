<?php
declare(strict_types=1);

/** Shared bootstrap for the HTTP entry point and CLI cron scripts (no controllers/middleware). */
$root = __DIR__;
require_once $root . '/config/database.php';
loadEnv();
foreach (['Response', 'Validator', 'Cache', 'RateLimit', 'AuditLog', 'Settings', 'Notifier', 'Totp', 'OpsLog'] as $h) {
    require_once "$root/helpers/$h.php";
}
foreach (['EmailTemplate', 'GeoIp', 'EmailService', 'EmailQueueWorker', 'CurrencyService', 'MatchService', 'EventBus', 'NotificationService'] as $s) {
    require_once "$root/services/$s.php";
}
NotificationService::register();
