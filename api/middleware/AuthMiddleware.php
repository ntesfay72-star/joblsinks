<?php
declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

final class AuthMiddleware
{
    public const ADMIN_ROLES = ['admin', 'superadmin'];

    private const COLUMNS = 'id,name,email,role,phone,avatar,resume,bio,skills,suspended,company_name,company_description,website,totp_enabled,email_digest,created_at,locale,email_verified,email_bounced,pending_email,preferred_currency,notify_prefs,digest_frequency';

    /**
     * Admin tokens live 2 hours (refresh via POST /admin/refresh); others JWT_TTL (default 24h).
     * $claims lets callers add e.g. ['imp' => adminId] for impersonation.
     */
    public static function issueToken(array $user, ?int $ttl = null, array $claims = []): string
    {
        $ttl ??= in_array($user['role'], self::ADMIN_ROLES, true) ? 7200 : (int)env('JWT_TTL', '86400');
        $now = time();
        return JWT::encode(array_merge([
            'iat' => $now,
            'exp' => $now + $ttl,
            'sub' => (int)$user['id'],
            'role' => $user['role'],
        ], $claims), self::secret(), 'HS256');
    }

    private static function secret(): string
    {
        $s = env('JWT_SECRET');
        if (!$s || strlen($s) < 16) Response::error('Server misconfigured: JWT_SECRET', 500);
        return $s;
    }

    private static function bearer(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($h === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp($k, 'Authorization') === 0) { $h = $v; break; }
            }
        }
        return preg_match('/^Bearer\s+(.+)$/i', $h, $m) ? $m[1] : null;
    }

    /** @return array|null user row (+ impersonated_by) or null when not authenticated. $why gets the failure reason. */
    private static function load(?string &$why = null): ?array
    {
        $token = self::bearer();
        if (!$token) { $why = 'missing'; return null; }
        try {
            $payload = JWT::decode($token, new Key(self::secret(), 'HS256'));
        } catch (\Throwable $e) { $why = 'invalid'; return null; }

        $stmt = db()->prepare('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?');
        $stmt->execute([(int)$payload->sub]);
        $user = $stmt->fetch();
        if (!$user) { $why = 'invalid'; return null; }
        if ((int)$user['suspended'] === 1) { $why = 'suspended'; return null; }
        $user['impersonated_by'] = isset($payload->imp) ? (int)$payload->imp : null;
        return $user;
    }

    /** Returns the authenticated user or aborts with 401/403. */
    public static function require(?string $role = null): array
    {
        $user = self::load($why);
        if (!$user) {
            if ($why === 'suspended') Response::error('Your account has been suspended', 403);
            Response::error($why === 'missing' ? 'Authentication required' : 'Invalid or expired token', 401);
        }
        if ($role !== null && $user['role'] !== $role) Response::error('Forbidden', 403);
        return $user;
    }

    /** Returns the user when a valid token is present, null otherwise (never aborts). */
    public static function optional(): ?array
    {
        return self::load();
    }
}
