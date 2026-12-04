<?php
declare(strict_types=1);

/** Approximate city lookup for the "new device" email. Fails soft (returns null). */
final class GeoIp
{
    public static function city(string $ip): ?string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
        if (env('GEOIP_ENABLED', '1') !== '1') return null;
        $key = 'geo:' . $ip;
        $hit = Cache::get($key);
        if ($hit !== null) return $hit === '' ? null : $hit;

        $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?fields=status,city,country';
        $body = null;
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2]);
            $body = curl_exec($c);
            curl_close($c);
        } else {
            $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 3]]));
        }
        $j = is_string($body) ? json_decode($body, true) : null;
        $label = ($j['status'] ?? '') === 'success' ? trim(($j['city'] ?? '') . ', ' . ($j['country'] ?? ''), ', ') : '';
        Cache::set($key, $label, 86400);
        return $label === '' ? null : $label;
    }
}
