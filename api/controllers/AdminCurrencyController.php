<?php
declare(strict_types=1);

/** Super Admin currency management + the public currency list. All mutations are audit-logged. */
final class AdminCurrencyController
{
    private static function me(array $a): int { return (int)$a['id']; }

    private static function row(string $code): array
    {
        $s = db()->prepare('SELECT * FROM currencies WHERE code = ?');
        $s->execute([strtoupper($code)]);
        $r = $s->fetch();
        if (!$r) Response::error('Currency not found', 404);
        return $r;
    }

    private static function usage(string $code): array
    {
        $q = fn(string $sql) => (function () use ($sql, $code) { $s = db()->prepare($sql); $s->execute([$code]); return (int)$s->fetchColumn(); })();
        return [
            'jobs' => $q('SELECT COUNT(*) FROM jobs WHERE currency = ?'),
            'donations' => $q('SELECT COUNT(*) FROM donations WHERE currency = ?'),
            'users' => $q('SELECT COUNT(*) FROM users WHERE preferred_currency = ?'),
        ];
    }

    private static function validated(array $in, bool $creating): array
    {
        Validator::make($in)->required(...($creating ? ['code', 'name', 'symbol', 'exchange_rate_to_usd'] : ['name', 'symbol']))
            ->max('name', 80)->max('symbol', 8)->validate();
        if ($creating && !preg_match('/^[A-Z]{3}$/', strtoupper(trim((string)$in['code'])))) Response::error('Currency code must be 3 letters (ISO 4217)', 422);
        $dp = isset($in['decimal_places']) && $in['decimal_places'] !== '' ? (int)$in['decimal_places'] : 2;
        if ($dp < 0 || $dp > 4) Response::error('decimal_places must be between 0 and 4', 422);
        $rate = null;
        if (isset($in['exchange_rate_to_usd']) && $in['exchange_rate_to_usd'] !== '') {
            if (!is_numeric($in['exchange_rate_to_usd']) || (float)$in['exchange_rate_to_usd'] <= 0 || (float)$in['exchange_rate_to_usd'] > 1e9) {
                Response::error('Exchange rate must be a positive number', 422);
            }
            $rate = round((float)$in['exchange_rate_to_usd'], 8);
        } elseif ($creating) {
            Response::error('Exchange rate is required', 422);
        }
        return [trim((string)$in['name']), trim((string)$in['symbol']), $dp, $rate];
    }

    /* ---------- public ---------- */
    public static function publicList(): void
    {
        $out = array_map(fn($c) => [
            'code' => $c['code'], 'name' => $c['name'], 'symbol' => $c['symbol'], 'decimal_places' => $c['decimal_places'],
            'rate' => $c['exchange_rate_to_usd'], 'is_default' => (bool)$c['is_default'],
        ], CurrencyService::getActive());
        Response::sendPublic(json_encode(['data' => $out, 'default' => CurrencyService::defaultCode()], JSON_UNESCAPED_UNICODE), 60);
    }

    /* ---------- admin ---------- */
    public static function list(): void
    {
        AdminMiddleware::require('superadmin');
        $rows = db()->query('SELECT * FROM currencies ORDER BY position, code')->fetchAll();
        foreach ($rows as &$r) {
            $r['usage'] = self::usage($r['code']);
            $r['exchange_rate_to_usd'] = (float)$r['exchange_rate_to_usd'];
        }
        Response::json(['data' => $rows]);
    }

    public static function create(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $in = Response::input();
        [$name, $symbol, $dp, $rate] = self::validated($in, true);
        $code = strtoupper(trim((string)$in['code']));
        $e = db()->prepare('SELECT 1 FROM currencies WHERE code = ?');
        $e->execute([$code]);
        if ($e->fetchColumn()) Response::error('That currency already exists', 409);
        $pos = (int)db()->query('SELECT COALESCE(MAX(position), 0) + 1 FROM currencies')->fetchColumn();
        db()->prepare('INSERT INTO currencies (code, name, symbol, decimal_places, exchange_rate_to_usd, position) VALUES (?,?,?,?,?,?)')
            ->execute([$code, $name, $symbol, $dp, $rate, $pos]);
        db()->prepare("INSERT INTO currency_history (code, rate, source) VALUES (?,?,'manual')")->execute([$code, $rate]);
        CurrencyService::invalidate();
        AuditLog::write(self::me($admin), 'currency.create', 'currency', null, ['code' => $code, 'rate' => $rate]);
        Response::json(['message' => 'Currency added', 'code' => $code], 201);
    }

    public static function update(string $code): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $cur = self::row($code);
        $in = Response::input();
        [$name, $symbol, $dp, $rate] = self::validated($in, false);
        if ($cur['code'] === 'USD' && $rate !== null && abs($rate - 1.0) > 1e-9) Response::error('USD is the base currency; its rate is always 1', 422);
        $newRate = $rate ?? (float)$cur['exchange_rate_to_usd'];
        db()->prepare('UPDATE currencies SET name=?, symbol=?, decimal_places=?, exchange_rate_to_usd=? WHERE code=?')->execute([$name, $symbol, $dp, $newRate, $cur['code']]);
        $rateChanged = abs($newRate - (float)$cur['exchange_rate_to_usd']) > 1e-9;
        if ($rateChanged) db()->prepare("INSERT INTO currency_history (code, rate, source) VALUES (?,?,'manual')")->execute([$cur['code'], $newRate]);
        CurrencyService::invalidate();
        AuditLog::write(self::me($admin), 'currency.update', 'currency', null, ['code' => $cur['code'], 'rate' => $rateChanged ? [(float)$cur['exchange_rate_to_usd'], $newRate] : null]);
        Response::json(['message' => 'Currency updated']);
    }

    public static function setDefault(string $code): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $cur = self::row($code);
        if (!(int)$cur['is_active']) Response::error('Activate the currency before making it the default', 422);
        self::makeDefault($cur['code']);
        AuditLog::write(self::me($admin), 'currency.set_default', 'currency', null, ['code' => $cur['code']]);
        Response::json(['message' => 'Default currency updated']);
    }

    /** Also used by AdminSettingsController when default_currency is changed there. */
    public static function makeDefault(string $code): void
    {
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->exec('UPDATE currencies SET is_default = 0');
        $pdo->prepare('UPDATE currencies SET is_default = 1 WHERE code = ?')->execute([$code]);
        $pdo->commit();
        Settings::set(['default_currency' => $code]);
        CurrencyService::invalidate();
    }

    public static function toggle(string $code): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $cur = self::row($code);
        $active = (int)!$cur['is_active'];
        if (!$active && (int)$cur['is_default']) Response::error('The default currency cannot be deactivated. Choose another default first.', 422);
        if (!$active && $cur['code'] === Settings::get('donation_currency', 'USD')) Response::error('This is the donation currency. Change it in Settings first.', 422);
        db()->prepare('UPDATE currencies SET is_active = ? WHERE code = ?')->execute([$active, $cur['code']]);
        CurrencyService::invalidate();
        AuditLog::write(self::me($admin), $active ? 'currency.activate' : 'currency.deactivate', 'currency', null, ['code' => $cur['code']]);
        Response::json(['is_active' => (bool)$active, 'message' => $active ? 'Currency activated' : 'Currency deactivated']);
    }

    public static function delete(string $code): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $cur = self::row($code);
        if ($cur['code'] === 'USD') Response::error('USD is the base currency and cannot be deleted', 422);
        if ((int)$cur['is_default']) Response::error('The default currency cannot be deleted', 422);
        $u = self::usage($cur['code']);
        if ($u['jobs'] > 0 || $u['donations'] > 0 || $u['users'] > 0) {
            Response::error("Currency is in use ({$u['jobs']} jobs, {$u['donations']} donations, {$u['users']} user preferences). Deactivate it instead.", 409, ['usage' => $u]);
        }
        db()->prepare('DELETE FROM currencies WHERE code = ?')->execute([$cur['code']]);
        CurrencyService::invalidate();
        AuditLog::write(self::me($admin), 'currency.delete', 'currency', null, ['code' => $cur['code']]);
        Response::json(['message' => 'Currency deleted']);
    }

    /** POST /admin/currencies/refresh {apply:false} -> diff preview; {apply:true} -> fetch again and write. */
    public static function refresh(): void
    {
        $admin = AdminMiddleware::require('superadmin');
        $apply = !empty(Response::input()['apply']);
        $r = CurrencyService::refreshFromApi($apply);
        if (!$r['ok']) Response::error((string)$r['error'], 502);
        if ($apply) AuditLog::write(self::me($admin), 'currency.refresh', 'currency', null, ['changed' => array_column($r['changes'], 'code')]);
        Response::json(['applied' => $apply, 'changes' => $r['changes'], 'message' => $apply ? 'Rates updated' : (count($r['changes']) ? 'Review the changes below' : 'Rates are already up to date')]);
    }

    public static function history(string $code): void
    {
        AdminMiddleware::require('superadmin');
        $cur = self::row($code);
        $s = db()->prepare('SELECT rate, source, created_at FROM currency_history WHERE code = ? ORDER BY id DESC LIMIT 30');
        $s->execute([$cur['code']]);
        Response::json(['data' => $s->fetchAll(), 'code' => $cur['code']]);
    }
}
