<?php
declare(strict_types=1);

final class ProfileController
{
    public static function show(): void
    {
        $user = AuthMiddleware::require();
        [$pct, $list] = self::completion($user);
        $user['completion'] = $pct;
        $user['checklist'] = $list;
        $user['notify_prefs'] = self::prefs($user['notify_prefs'] ?? null);
        Response::json(['user' => $user]);
    }

    public static function update(): void
    {
        $user = AuthMiddleware::require();
        $in = Response::input();
        Validator::make($in)->required('name')->max('name', 120)->max('phone', 40)->max('bio', 2000)->max('skills', 2000)
            ->max('company_name', 150)->max('company_description', 3000)->max('website', 255)->url('website')
            ->validate();

        $n = fn(string $k) => ($in[$k] ?? '') !== '' ? trim((string)$in[$k]) : null;
        $employer = $user['role'] === 'employer';

        db()->prepare(
            'UPDATE users SET name=?, phone=?, bio=?, skills=?, company_name=?, company_description=?, website=? WHERE id=?'
        )->execute([
            trim($in['name']), $n('phone'), $n('bio'), $n('skills'),
            $employer ? $n('company_name') : $user['company_name'],
            $employer ? $n('company_description') : $user['company_description'],
            $employer ? $n('website') : $user['website'],
            $user['id'],
        ]);
        if ($employer) Cache::flush('jobs', 'suggest'); // company name appears in job lists
        $fresh = AuthMiddleware::require();
        [$pct, $list] = self::completion($fresh);
        $fresh['completion'] = $pct;
        $fresh['checklist'] = $list;
        $fresh['notify_prefs'] = self::prefs($fresh['notify_prefs'] ?? null);
        Response::json(['user' => $fresh, 'message' => 'Profile updated']);
    }

    /** Normalised category toggles (missing = enabled). */
    public static function prefs(?string $json): array
    {
        $p = json_decode((string)$json, true) ?: [];
        $out = [];
        foreach (NotificationService::CATEGORIES as $c) $out[$c] = ($p[$c] ?? true) !== false;
        return $out;
    }

    /** PUT /profile/email-settings {notify_prefs:{applications,employer,job_alerts,reminders}, digest_frequency} */
    public static function updateEmailSettings(): void
    {
        $user = AuthMiddleware::require();
        $in = Response::input();
        Validator::make($in)->in('digest_frequency', ['instant', 'daily', 'weekly', 'off'])->validate();
        $prefs = self::prefs($user['notify_prefs'] ?? null);
        foreach ((array)($in['notify_prefs'] ?? []) as $k => $v) {
            if (in_array($k, NotificationService::CATEGORIES, true)) $prefs[$k] = !empty($v);
        }
        db()->prepare('UPDATE users SET notify_prefs = ?, digest_frequency = ? WHERE id = ?')
            ->execute([json_encode($prefs), $in['digest_frequency'] ?? $user['digest_frequency'], $user['id']]);
        Response::json(['message' => 'Email settings saved', 'notify_prefs' => $prefs, 'digest_frequency' => $in['digest_frequency'] ?? $user['digest_frequency']]);
    }

    /** PUT /profile/locale {locale} — language used for emails. */
    public static function updateLocale(): void
    {
        $user = AuthMiddleware::require();
        $in = Response::input();
        Validator::make($in)->required('locale')->in('locale', EmailTemplate::LOCALES)->validate();
        db()->prepare('UPDATE users SET locale = ? WHERE id = ?')->execute([$in['locale'], $user['id']]);
        Response::json(['locale' => $in['locale']]);
    }

    /** PUT /profile/preferred-currency {currency} (null/"" clears it) */
    public static function updatePreferredCurrency(): void
    {
        $user = AuthMiddleware::require();
        $in = Response::input();
        $c = strtoupper(trim((string)($in['currency'] ?? '')));
        if ($c !== '' && !CurrencyService::exists($c)) Response::error('Unknown or inactive currency', 422);
        db()->prepare('UPDATE users SET preferred_currency = ? WHERE id = ?')->execute([$c !== '' ? $c : null, $user['id']]);
        Response::json(['preferred_currency' => $c !== '' ? $c : null]);
    }

    public static function uploadResume(): void
    {
        $user = AuthMiddleware::require('seeker');
        $file = $_FILES['resume'] ?? null;
        Validator::resumeFile($file);
        $path = Validator::storeResume($file);

        db()->prepare('UPDATE users SET resume = ? WHERE id = ?')->execute([$path, $user['id']]);
        Response::json(['resume' => $path, 'message' => 'Resume uploaded'], 201);
    }

    /** Seeker downloads / previews their own profile resume. */
    public static function myResume(): void
    {
        $user = AuthMiddleware::require('seeker');
        if (empty($user['resume'])) Response::error('No resume uploaded', 404);
        self::streamFile($user['resume']);
    }

    /** POST /profile/avatar — profile photo (seekers) or company logo (employers). */
    public static function uploadAvatar(): void
    {
        $user = AuthMiddleware::require();
        $ext = Validator::imageFile($_FILES['avatar'] ?? null);
        $path = Validator::storeUpload($_FILES['avatar'], 'avatars', $ext, $user['id'] . '_');

        if (!empty($user['avatar'])) {
            $old = realpath(dirname(__DIR__, 2) . '/public/uploads/' . $user['avatar']);
            $base = realpath(dirname(__DIR__, 2) . '/public/uploads/avatars');
            if ($old && $base && str_starts_with($old, $base . DIRECTORY_SEPARATOR)) @unlink($old);
        }
        db()->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$path, $user['id']]);
        Cache::flush('jobs');
        Response::json(['avatar' => $path, 'message' => 'Photo updated'], 201);
    }

    /** GET /avatar/{userId} — public, cacheable image stream. */
    public static function avatar(int $id): void
    {
        $s = db()->prepare('SELECT avatar FROM users WHERE id = ?');
        $s->execute([$id]);
        $rel = (string)$s->fetchColumn();
        $base = realpath(dirname(__DIR__, 2) . '/public/uploads/avatars');
        $full = $rel !== '' && $base ? realpath(dirname(__DIR__, 2) . '/public/uploads/' . $rel) : false;
        if (!$full || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) Response::error('Not found', 404);

        $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $etag = '"' . md5($full . filemtime($full)) . '"';
        header('Cache-Control: public, max-age=86400');
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
        header('Content-Type: ' . ($types[strtolower(pathinfo($full, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($full));
        readfile($full);
        exit;
    }

    /** @return array{0:int,1:array<string,bool>} percentage + checklist */
    public static function completion(array $u): array
    {
        $items = $u['role'] === 'employer'
            ? ['photo' => $u['avatar'], 'company_name' => $u['company_name'], 'description' => $u['company_description'], 'website' => $u['website'], 'phone' => $u['phone']]
            : ['photo' => $u['avatar'], 'bio' => $u['bio'], 'skills' => $u['skills'], 'resume' => $u['resume'], 'phone' => $u['phone']];
        $list = array_map(fn($v) => !empty($v), $items);
        $pct = (int)round(count(array_filter($list)) / count($list) * 100);
        return [$pct, $list];
    }

    public static function streamFile(string $relative): never
    {
        $base = realpath(dirname(__DIR__, 2) . '/public/uploads');
        $full = $base ? realpath($base . '/' . $relative) : false;
        if (!$full || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) {
            Response::error('File not found', 404);
        }
        $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
        $types = [
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($full));
        header('Content-Disposition: attachment; filename="resume.' . $ext . '"');
        readfile($full);
        exit;
    }
}
