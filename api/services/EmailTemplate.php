<?php
declare(strict_types=1);

/**
 * Renders api/templates/email/{locale}/{key}.{html,txt,subject}.
 *   {{name}}   -> HTML-escaped in .html, raw in .txt / .subject
 *   {{{name}}} -> raw (only used for pre-escaped blocks such as digest rows)
 * Unknown locales / missing templates fall back to English.
 */
final class EmailTemplate
{
    public const LOCALES = ['en', 'am', 'ti'];

    public static function dir(): string
    {
        return dirname(__DIR__) . '/templates/email';
    }

    public static function locale(?string $l): string
    {
        return in_array($l, self::LOCALES, true) ? $l : 'en';
    }

    /** Localized word (status/role/metric...) from templates/email/words.php. */
    public static function word(string $group, string $key, string $locale): string
    {
        static $w = null;
        $w ??= require self::dir() . '/words.php';
        return $w[$group][self::locale($locale)][$key] ?? $w[$group]['en'][$key] ?? $key;
    }

    public static function exists(string $key): bool
    {
        return is_file(self::dir() . "/en/$key.html");
    }

    /** @return array{subject:string,html:string,text:string,locale:string} */
    public static function render(string $key, string $locale, array $data): array
    {
        if (!preg_match('/^[a-z_]+\.[a-z_]+$/', $key) || !self::exists($key)) {
            throw new \InvalidArgumentException("Unknown email template: $key");
        }
        $locale = self::locale($locale);
        $base = self::dir() . "/$locale/$key";
        if (!is_file("$base.html")) { $locale = 'en'; $base = self::dir() . "/en/$key"; }

        $data += [
            'site_name' => Settings::get('site_name', 'JobSeeker'),
            'support_email' => Settings::get('support_email', ''),
            'app_url' => rtrim((string)env('APP_URL', 'http://localhost:8000'), '/'),
            'year' => date('Y'),
        ];
        $html = (string)file_get_contents("$base.html");
        $subject = trim((string)@file_get_contents("$base.subject"));
        $text = is_file("$base.txt")
            ? (string)file_get_contents("$base.txt")
            : trim(html_entity_decode(strip_tags(preg_replace('#<(br|/p|/tr)>#i', "\n", $html))));

        return [
            'subject' => str_replace(["\r", "\n"], ' ', self::fill($subject, $data, false)),
            'html' => self::fill($html, $data, true),
            'text' => self::fill($text, $data, false),
            'locale' => $locale,
        ];
    }

    private static function fill(string $tpl, array $data, bool $escape): string
    {
        $tpl = preg_replace_callback('/\{\{\{(\w+)\}\}\}/', fn($m) => (string)($data[$m[1]] ?? ''), $tpl);
        return preg_replace_callback('/\{\{(\w+)\}\}/', function ($m) use ($data, $escape) {
            $v = (string)($data[$m[1]] ?? '');
            return $escape ? htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $v;
        }, $tpl);
    }
}
