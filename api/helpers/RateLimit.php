<?php
declare(strict_types=1);

/**
 * File-based token bucket per IP. Capacity = $perMin tokens, refilled continuously
 * at $perMin/60 tokens per second. Exceeding it returns 429 + Retry-After.
 */
final class RateLimit
{
    public static function hit(string $bucket, int $perMin): void
    {
        if (env('RATE_LIMIT_ENABLED', '1') === '0') return;

        $dir = dirname(__DIR__) . '/cache/rate';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (random_int(1, 100) === 1) self::gc($dir);

        $file = $dir . '/' . preg_replace('/[^a-z0-9_]/i', '', $bucket) . '_' . md5(Response::clientIp()) . '.json';
        $fp = @fopen($file, 'c+');
        if (!$fp) return; // fail open if the cache dir is not writable
        flock($fp, LOCK_EX);

        $state = json_decode((string)stream_get_contents($fp), true);
        $now = microtime(true);
        $rate = $perMin / 60;
        $tokens = is_array($state)
            ? min((float)$perMin, (float)$state['t'] + ($now - (float)$state['ts']) * $rate)
            : (float)$perMin;

        if ($tokens < 1) {
            flock($fp, LOCK_UN);
            fclose($fp);
            $retry = max(1, (int)ceil((1 - $tokens) / $rate));
            header('Retry-After: ' . $retry);
            Response::error('Too many requests. Please slow down.', 429, ['retry_after' => $retry]);
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode(['t' => $tokens - 1, 'ts' => $now]));
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    private static function gc(string $dir): void
    {
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            if (@filemtime($f) < time() - 3600) @unlink($f);
        }
    }
}
