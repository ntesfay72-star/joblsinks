<?php
declare(strict_types=1);

final class Response
{
    public static function json(mixed $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $code = 400, array $extra = []): never
    {
        self::json(array_merge(['error' => $message], $extra), $code);
    }

    /** Standard list envelope: { data, page, limit, total, hasMore, ...extra } */
    public static function paginated(array $rows, int $page, int $limit, int $total, array $extra = []): never
    {
        self::json(array_merge([
            'data' => $rows, 'page' => $page, 'limit' => $limit,
            'total' => $total, 'hasMore' => $page * $limit < $total,
        ], $extra));
    }

    /** Read ?page&limit (limit capped at 50). Returns [page, limit, offset]. */
    public static function paging(int $defaultLimit = 20): array
    {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(50, max(1, (int)($_GET['limit'] ?? $defaultLimit)));
        return [$page, $limit, ($page - 1) * $limit];
    }

    /** Public, cacheable JSON with a hash-based ETag; answers 304 when unchanged. */
    public static function sendPublic(string $json, int $ttl = 300): never
    {
        $tag = md5($json);
        header('Cache-Control: public, max-age=' . $ttl);
        header('ETag: "' . $tag . '"');
        header('Vary: Accept-Encoding, Origin');
        if (str_contains($_SERVER['HTTP_IF_NONE_MATCH'] ?? '', $tag)) {
            http_response_code(304);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo $json;
        exit;
    }

    /** Request body as array (JSON or form). */
    public static function input(): array
    {
        static $cached = null;
        if ($cached !== null) return $cached;
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($ct, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            $d = json_decode($raw ?: '[]', true);
            $cached = is_array($d) ? $d : [];
        } else {
            $cached = $_POST;
        }
        return $cached;
    }

    /** Client IP. X-Forwarded-For is only honoured when TRUST_PROXY=1 (behind your own proxy). */
    public static function clientIp(): string
    {
        if (env('TRUST_PROXY') === '1' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (env('TRUST_PROXY') === '1' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    public static function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store'); // user-specific by default; public endpoints override
        if (env('APP_ENV') === 'production') {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public static function cors(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '') {
            $allowed = env('APP_ENV') === 'production'
                ? [rtrim((string)env('APP_URL', ''), '/')]
                : [rtrim((string)env('APP_URL', 'http://localhost:8000'), '/'), 'http://localhost:8000', 'http://127.0.0.1:8000'];
            if (in_array($origin, $allowed, true)) {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Access-Control-Allow-Credentials: true');
                header('Vary: Origin');
                header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token, X-Prefetch, If-None-Match');
                header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
                header('Access-Control-Expose-Headers: Retry-After, ETag, Content-Disposition, X-Backup-Name');
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}
