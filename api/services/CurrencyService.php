<?php
declare(strict_types=1);

/**
 * Currencies are stored as "units of this currency per 1 USD" (exchange_rate_to_usd): USD=1, ETB=130, EUR=0.92.
 *   convert(a, from, to) = a / rate[from] * rate[to]
 * Rates are cached in api/cache/currencies.json for 5 minutes and invalidated on every admin edit.
 */
final class CurrencyService
{
    private const TTL = 300;

    private static ?array $mem = null;

    private static function file(): string
    {
        return dirname(__DIR__) . '/cache/currencies.json';
    }

    /** @return array<string,array> all currencies (active or not) keyed by code */
    public static function all(): array
    {
        if (self::$mem !== null) return self::$mem;
        $f = self::file();
        if (is_file($f) && (time() - (int)filemtime($f)) < self::TTL) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j) && $j) return self::$mem = $j;
        }
        try {
            $rows = db()->query('SELECT code,name,symbol,decimal_places,exchange_rate_to_usd,is_active,is_default,position,updated_at FROM currencies ORDER BY position, code')->fetchAll();
        } catch (\Throwable $e) {
            $rows = [['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'exchange_rate_to_usd' => '1', 'is_active' => 1, 'is_default' => 1, 'position' => 0, 'updated_at' => null]];
        }
        $map = [];
        foreach ($rows as $r) {
            $r['decimal_places'] = (int)$r['decimal_places'];
            $r['exchange_rate_to_usd'] = (float)$r['exchange_rate_to_usd'];
            $r['is_active'] = (int)$r['is_active'];
            $r['is_default'] = (int)$r['is_default'];
            $map[$r['code']] = $r;
        }
        $tmp = $f . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($map, JSON_UNESCAPED_UNICODE)) !== false) @rename($tmp, $f);
        return self::$mem = $map;
    }

    public static function invalidate(): void
    {
        self::$mem = null;
        @unlink(self::file());
        Cache::flush('jobs'); // cached job lists embed converted salary filters
    }

    /** Active currencies, ordered. */
    public static function getActive(): array
    {
        return array_values(array_filter(self::all(), fn($c) => $c['is_active'] === 1));
    }

    public static function exists(string $code, bool $activeOnly = true): bool
    {
        $c = self::all()[strtoupper($code)] ?? null;
        return $c !== null && (!$activeOnly || $c['is_active'] === 1);
    }

    public static function defaultCode(): string
    {
        foreach (self::all() as $c) if ($c['is_default'] === 1) return $c['code'];
        return 'USD';
    }

    public static function rate(string $code): float
    {
        $r = self::all()[strtoupper($code)]['exchange_rate_to_usd'] ?? null;
        return ($r && $r > 0) ? (float)$r : 1.0;
    }

    public static function decimals(string $code): int
    {
        return (int)(self::all()[strtoupper($code)]['decimal_places'] ?? 2);
    }

    public static function convert(float $amount, string $from, string $to): float
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if ($from === $to) return $amount;
        return $amount / self::rate($from) * self::rate($to);
    }

    /** Minor units (cents) -> major amount using the currency's decimals. */
    public static function fromMinor(int $minor, string $code): float
    {
        return $minor / (10 ** self::decimals($code));
    }

    public static function toMinor(float $amount, string $code): int
    {
        return (int)round($amount * (10 ** self::decimals($code)));
    }

    public static function format(float $amount, string $code, string $locale = 'en'): string
    {
        $code = strtoupper($code);
        $dp = self::decimals($code);
        $map = ['en' => 'en_US', 'am' => 'am_ET', 'ti' => 'ti_ET'];
        if (class_exists(\NumberFormatter::class)) {
            $f = new \NumberFormatter($map[$locale] ?? $locale, \NumberFormatter::CURRENCY);
            $f->setAttribute(\NumberFormatter::FRACTION_DIGITS, $dp);
            $out = $f->formatCurrency($amount, $code);
            if (is_string($out) && $out !== '') return $out;
        }
        $num = number_format($amount, $dp, '.', ',');
        $sym = self::all()[$code]['symbol'] ?? $code;
        return mb_strlen($sym) === 1 ? $sym . $num : $num . ' ' . $sym;
    }

    public static function formatMinor(int $minor, string $code, string $locale = 'en'): string
    {
        return self::format(self::fromMinor($minor, $code), $code, $locale);
    }

    /* ------------------------------------------------------ remote refresh */

    /** @return array<string,float>|null rates per 1 USD from open.er-api.com */
    public static function fetchRemote(): ?array
    {
        $url = 'https://open.er-api.com/v6/latest/USD';
        $body = null;
        if (function_exists('curl_init')) {
            $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true]);
            $body = curl_exec($c);
            curl_close($c);
        } else {
            $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 10]]));
        }
        $j = is_string($body) ? json_decode($body, true) : null;
        return ($j['result'] ?? '') === 'success' && is_array($j['rates'] ?? null) ? $j['rates'] : null;
    }

    /**
     * Compare stored rates with the remote ones. With $apply=true also writes them (+ history).
     * @return array{ok:bool,changes:list<array>,error:?string}
     */
    public static function refreshFromApi(bool $apply = false): array
    {
        $remote = self::fetchRemote();
        if (!$remote) return ['ok' => false, 'changes' => [], 'error' => 'Could not reach the exchange-rate API'];
        $changes = [];
        foreach (self::all() as $code => $c) {
            if ($code === 'USD' || !isset($remote[$code]) || (float)$remote[$code] <= 0) continue;
            $old = (float)$c['exchange_rate_to_usd'];
            $new = round((float)$remote[$code], 8);
            if (abs($new - $old) < 1e-9) continue;
            $changes[] = ['code' => $code, 'old' => $old, 'new' => $new, 'change_pct' => $old > 0 ? round(($new - $old) / $old * 100, 2) : null];
        }
        if ($apply && $changes) {
            $upd = db()->prepare('UPDATE currencies SET exchange_rate_to_usd = ? WHERE code = ?');
            $his = db()->prepare("INSERT INTO currency_history (code, rate, source) VALUES (?,?,'openexchangerates')");
            foreach ($changes as $ch) { $upd->execute([$ch['new'], $ch['code']]); $his->execute([$ch['code'], $ch['new']]); }
            self::invalidate();
        }
        return ['ok' => true, 'changes' => $changes, 'error' => null];
    }
}
