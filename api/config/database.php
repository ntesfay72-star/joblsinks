<?php
declare(strict_types=1);

function env(string $key, ?string $default = null): ?string
{
    $v = $_ENV[$key] ?? getenv($key);
    return ($v === false || $v === null || $v === '') ? $default : (string)$v;
}

function loadEnv(): void
{
    $root = dirname(__DIR__, 2);
    $autoload = $root . '/vendor/autoload.php';
    if (file_exists($autoload)) {
        require_once $autoload;
        if (class_exists(\Dotenv\Dotenv::class) && file_exists($root . '/.env')) {
            \Dotenv\Dotenv::createImmutable($root)->safeLoad();
            return;
        }
    }
    // Fallback minimal .env parser (when composer deps are not installed)
    $file = $root . '/.env';
    if (is_readable($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$k, $v] = explode('=', $line, 2);
            $_ENV[trim($k)] = trim($v, " \t\"'");
        }
    }
}

require_once __DIR__ . '/PgCompatPDO.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    // Render PostgreSQL supplies DATABASE_URL. Local deployments may use DB_* variables.
    $url = env('DATABASE_URL');
    if ($url) {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host']) || empty($parts['path'])) {
            throw new RuntimeException('DATABASE_URL is not a valid PostgreSQL connection URL.');
        }
        $dbName = ltrim($parts['path'], '/');
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=require',
            $parts['host'], $parts['port'] ?? 5432, $dbName);
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
        $pass = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';
    } else {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
            env('DB_HOST', '127.0.0.1'), env('DB_PORT', '5432'), env('DB_NAME', 'job_seeker'), env('DB_SSLMODE', 'prefer'));
        $user = env('DB_USER', 'postgres');
        $pass = env('DB_PASS', '');
    }

    $pdo = new PgCompatPDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => env('DB_PERSISTENT', '0') === '1',
    ]);
    return $pdo;
}
