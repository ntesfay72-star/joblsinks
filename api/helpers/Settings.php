<?php
declare(strict_types=1);

final class Settings
{
    public const DEFAULTS = [
        'site_name' => 'JobSeeker',
        'currency' => 'USD',
        'etb_rate' => '120',
        'max_resume_mb' => '5',
        'max_jobs_per_employer' => '50',
        'auto_approve' => '0',
        'logo_url' => '', 'favicon_url' => '', 'support_email' => 'support@example.com', 'support_phone' => '',
        'default_language' => 'en', 'default_currency' => 'USD', 'donation_currency' => 'USD', 'donation_amounts' => '3,5,10',
        'allowed_file_types' => 'pdf,doc,docx',
        'enable_recommendations' => '1', 'enable_weekly_digest' => '1', 'allow_employer_registration' => '1', 'maintenance_mode' => '0',
        'email_per_user_hour' => '10', 'email_daily_limit' => '500', 'require_email_verification' => '1', 'match_threshold' => '70',
    ];

    /** Keys safe to expose to anonymous visitors (GET /api/settings/public). */
    public const PUBLIC_KEYS = ['site_name', 'logo_url', 'favicon_url', 'support_email', 'support_phone', 'default_language', 'default_currency',
        'donation_currency', 'donation_amounts', 'max_resume_mb', 'allowed_file_types', 'enable_recommendations', 'allow_employer_registration',
        'maintenance_mode', 'require_email_verification'];

    public static function publicSubset(): array
    {
        return array_intersect_key(self::all(), array_flip(self::PUBLIC_KEYS));
    }

    public static function all(): array
    {
        try {
            $json = Cache::remember('settings:all', 300, function () {
                $rows = db()->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
                return json_encode(array_merge(self::DEFAULTS, $rows));
            });
            return json_decode($json, true) ?: self::DEFAULTS;
        } catch (\Throwable $e) {
            return self::DEFAULTS; // table missing (migration not run yet)
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::all()[$key] ?? $default;
    }

    public static function set(array $values): void
    {
        $stmt = db()->prepare('INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value');
        foreach ($values as $k => $v) $stmt->execute([$k, (string)$v]);
        Cache::flush('settings');
    }
}
