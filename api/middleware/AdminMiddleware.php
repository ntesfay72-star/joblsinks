<?php
declare(strict_types=1);

final class AdminMiddleware
{
    /**
     * AdminMiddleware::require('admin')      -> admin or superadmin
     * AdminMiddleware::require('superadmin') -> superadmin only
     * Also enforces the double-submit CSRF cookie on every state-changing request and
     * writes a generic audit entry when the handler did not log anything itself.
     */
    public static function require(string $level = 'admin'): array
    {
        $user = AuthMiddleware::require();
        if (!in_array($user['role'], AuthMiddleware::ADMIN_ROLES, true)) Response::error('Forbidden', 403);
        if ($level === 'superadmin' && $user['role'] !== 'superadmin') Response::error('Super admin access required', 403);

        self::csrf();
        self::autoLog($user);
        return $user;
    }

    private static function csrf(): void
    {
        if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true)) return;
        $cookie = (string)($_COOKIE['csrf_token'] ?? '');
        $header = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($cookie === '' || !hash_equals($cookie, $header)) Response::error('CSRF token mismatch', 403);
    }

    /** GET /admin/csrf — (re)issues the double-submit cookie and returns the same token. */
    public static function issueCsrf(): string
    {
        $t = (string)($_COOKIE['csrf_token'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $t)) $t = bin2hex(random_bytes(32));
        setcookie('csrf_token', $t, [
            'expires' => 0, 'path' => '/', 'secure' => Response::isHttps(),
            'httponly' => false, // the admin JS must read it to echo it in the X-CSRF-Token header
            'samesite' => 'Strict',
        ]);
        return $t;
    }

    private static function autoLog(array $user): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') return;
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
        AuditLog::$logged = false;
        register_shutdown_function(function () use ($user, $method, $path) {
            if (!AuditLog::$logged && http_response_code() < 400) {
                AuditLog::write((int)$user['id'], 'admin.request', null, null, ['method' => $method, 'path' => $path]);
            }
        });
    }
}
