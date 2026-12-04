<?php
declare(strict_types=1);

/** Super Admin site settings + the public, safe subset for the frontend. */
final class AdminSettingsController
{
    public static function publicSettings(): void
    {
        $s = Settings::publicSubset();
        $s['donation_amounts'] = array_values(array_filter(array_map('floatval', explode(',', (string)$s['donation_amounts'])), fn($n) => $n > 0));
        $s['currencies'] = array_map(fn($c) => ['code' => $c['code'], 'symbol' => $c['symbol'], 'decimal_places' => $c['decimal_places'], 'rate' => $c['exchange_rate_to_usd']], CurrencyService::getActive());
        Response::sendPublic(json_encode($s, JSON_UNESCAPED_UNICODE), 60);
    }

    public static function get(): void
    {
        AdminMiddleware::require('superadmin');
        Response::json(['data' => Settings::all(), 'currencies' => array_column(CurrencyService::getActive(), 'code')]);
    }

    public static function update(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $in = Response::input();
        $v = Validator::make($in)->max('site_name', 60)->max('support_phone', 30)->max('support_email', 190)
            ->integer('max_resume_mb', 1, 20)->integer('max_jobs_per_employer', 1, 500)
            ->integer('email_per_user_hour', 1, 1000)->integer('email_daily_limit', 1, 100000)->integer('match_threshold', 1, 100);
        foreach (['auto_approve', 'enable_recommendations', 'enable_weekly_digest', 'allow_employer_registration', 'maintenance_mode', 'require_email_verification'] as $flag) {
            if (isset($in[$flag])) $in[$flag] = !empty($in[$flag]) && $in[$flag] !== '0' ? '1' : '0';
        }
        $v->in('default_language', ['en', 'am', 'ti'])->validate();

        if (isset($in['site_name']) && trim((string)$in['site_name']) === '') Response::error('Site name cannot be empty', 422);
        if (!empty($in['support_email']) && !filter_var($in['support_email'], FILTER_VALIDATE_EMAIL)) Response::error('Support email is not valid', 422);
        foreach (['logo_url', 'favicon_url'] as $k) {
            if (!empty($in[$k]) && !preg_match('#^(https?://|/)[^\s<>"\']{1,250}$#', (string)$in[$k])) Response::error("$k must be an http(s) URL or a path starting with /", 422);
        }
        foreach (['default_currency', 'donation_currency'] as $k) {
            if (isset($in[$k])) {
                $in[$k] = strtoupper(trim((string)$in[$k]));
                if (!CurrencyService::exists($in[$k])) Response::error("$k must be an active currency", 422);
            }
        }
        if (isset($in['donation_amounts'])) {
            $parts = array_filter(array_map('trim', explode(',', (string)$in['donation_amounts'])), fn($x) => $x !== '');
            foreach ($parts as $p) if (!is_numeric($p) || (float)$p <= 0 || (float)$p > 100000) Response::error('Donation amounts must be positive numbers separated by commas', 422);
            if (!$parts || count($parts) > 8) Response::error('Provide between 1 and 8 donation amounts', 422);
            $in['donation_amounts'] = implode(',', $parts);
        }
        if (isset($in['allowed_file_types'])) {
            $types = array_values(array_intersect(array_map('trim', explode(',', strtolower((string)$in['allowed_file_types']))), ['pdf', 'doc', 'docx']));
            if (!$types) Response::error('Allowed file types must include at least one of: pdf, doc, docx', 422);
            $in['allowed_file_types'] = implode(',', $types);
        }

        $before = Settings::all();
        $clean = [];
        foreach (array_keys(Settings::DEFAULTS) as $k) {
            if (array_key_exists($k, $in)) $clean[$k] = is_bool($in[$k]) ? (string)(int)$in[$k] : trim((string)$in[$k]);
        }
        if (isset($clean['default_currency']) && $clean['default_currency'] !== CurrencyService::defaultCode()) {
            AdminCurrencyController::makeDefault($clean['default_currency']);
        }
        Settings::set($clean);
        $changed = array_keys(array_filter($clean, fn($val, $k) => (string)($before[$k] ?? '') !== (string)$val, ARRAY_FILTER_USE_BOTH));
        AuditLog::write((int)$admin['id'], 'settings.update', 'settings', null, ['changed' => $changed]);
        Response::json(['data' => Settings::all(), 'message' => 'Settings saved']);
    }
}
