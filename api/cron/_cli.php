<?php
declare(strict_types=1);
// Shared preamble for cron scripts: CLI only, loads the app, provides a timing/heartbeat wrapper.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once dirname(__DIR__) . '/bootstrap.php';

/** Runs $fn, records a heartbeat in cron_runs (visible on the System health page), prints the result. */
function cron_run(string $name, callable $fn): void
{
    $t = microtime(true);
    try {
        $msg = (string)$fn();
        OpsLog::cron($name, 'ok', (int)round((microtime(true) - $t) * 1000), $msg);
        echo date('c') . " [$name] $msg\n";
    } catch (\Throwable $e) {
        OpsLog::error("cron $name failed: " . $e->getMessage(), $e->getTraceAsString());
        OpsLog::cron($name, 'error', (int)round((microtime(true) - $t) * 1000), $e->getMessage());
        fwrite(STDERR, date('c') . " [$name] ERROR " . $e->getMessage() . "\n");
        exit(1);
    }
}
