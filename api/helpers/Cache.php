<?php
declare(strict_types=1);

/**
 * Tiny file-based cache (no Redis needed). Keys look like "group:identifier";
 * the group is used to invalidate many entries at once (Cache::flush('jobs')).
 * Files live in api/cache/data (denied by api/cache/.htaccess).
 */
final class Cache
{
    private static function dir(): string
    {
        $d = dirname(__DIR__) . '/cache/data';
        if (!is_dir($d)) @mkdir($d, 0755, true);
        return $d;
    }

    private static function group(string $key): string
    {
        return preg_replace('/[^a-z0-9]/i', '', explode(':', $key, 2)[0]) ?: 'misc';
    }

    private static function file(string $key): string
    {
        return self::dir() . '/' . self::group($key) . '_' . md5($key) . '.cache';
    }

    private static function enabled(): bool
    {
        return env('CACHE_ENABLED', '1') !== '0';
    }

    public static function get(string $key): ?string
    {
        if (!self::enabled()) return null;
        $f = self::file($key);
        $raw = @file_get_contents($f);
        if ($raw === false) return null;
        $nl = strpos($raw, "\n");
        if ($nl === false) return null;
        if ((int)substr($raw, 0, $nl) < time()) { @unlink($f); return null; }
        return substr($raw, $nl + 1);
    }

    public static function set(string $key, string $value, int $ttl = 300): void
    {
        if (!self::enabled()) return;
        @file_put_contents(self::file($key), (time() + $ttl) . "\n" . $value, LOCK_EX);
    }

    /** Return the cached string or compute (and store) it. */
    public static function remember(string $key, int $ttl, callable $fn): string
    {
        $hit = self::get($key);
        if ($hit !== null) return $hit;
        $val = (string)$fn();
        self::set($key, $val, $ttl);
        return $val;
    }

    /** Invalidate every key of a group, e.g. 'jobs', 'categories', 'settings'. */
    public static function flush(string ...$groups): void
    {
        foreach ($groups as $g) {
            foreach (glob(self::dir() . '/' . preg_replace('/[^a-z0-9]/i', '', $g) . '_*.cache') ?: [] as $f) @unlink($f);
        }
    }
}
