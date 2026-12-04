<?php
declare(strict_types=1);
/**
 * Optional daily exchange-rate refresh from open.er-api.com (rates are also editable by hand in Admin → Currencies):
 *   15 3 * * * php /var/www/api/cron/currency_refresh.php >> /var/log/currency_refresh.log 2>&1
 * Set CURRENCY_AUTO_REFRESH=0 in .env to make this a no-op (manual rates only).
 */
require __DIR__ . '/_cli.php';

cron_run('currency_refresh', function () {
    if (env('CURRENCY_AUTO_REFRESH', '1') === '0') return 'disabled (CURRENCY_AUTO_REFRESH=0)';
    $r = CurrencyService::refreshFromApi(true);
    if (!$r['ok']) throw new RuntimeException((string)$r['error']);
    return count($r['changes']) . ' rate(s) updated';
});
