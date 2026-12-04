<?php
declare(strict_types=1);

/**
 * Transitional SQL compatibility layer for the legacy JobLink query set.
 * Keeps the application on PDO while translating common MySQL expressions to PostgreSQL.
 * Unsupported vendor-specific SQL should be rewritten explicitly, not silently accepted.
 */
final class PgCompatPDO extends PDO
{
    public function __construct(string $dsn, ?string $username = null, ?string $password = null, array $options = [])
    {
        parent::__construct($dsn, $username, $password, $options);
    }

    public static function translate(string $sql): string
    {
        $sql = preg_replace('/\bNOW\s*\(\s*\)/i', 'CURRENT_TIMESTAMP', $sql) ?? $sql;
        $sql = preg_replace('/\bCURDATE\s*\(\s*\)/i', 'CURRENT_DATE', $sql) ?? $sql;
        $sql = preg_replace('/\bIFNULL\s*\(/i', 'COALESCE(', $sql) ?? $sql;

        // MySQL date arithmetic with literal intervals.
        $sql = preg_replace_callback('/DATE_ADD\(\s*([^,]+)\s*,\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*\)/i',
            static fn($m) => '(' . $m[1] . ' + INTERVAL \'P' . self::intervalIso((int)$m[2], strtoupper($m[3])) . '\')', $sql) ?? $sql;
        $sql = preg_replace_callback('/DATE_SUB\(\s*([^,]+)\s*,\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*\)/i',
            static fn($m) => '(' . $m[1] . ' - INTERVAL \'P' . self::intervalIso((int)$m[2], strtoupper($m[3])) . '\')', $sql) ?? $sql;

        // Parameterized intervals are rewritten to multiplication by a typed interval.
        $sql = preg_replace('/DATE_ADD\(\s*([^,]+)\s*,\s*INTERVAL\s*\?\s+(SECOND|MINUTE|HOUR|DAY|WEEK)\s*\)/i',
            '($1 + (? * INTERVAL \'1 $2\'))', $sql) ?? $sql;
        $sql = preg_replace('/DATE_SUB\(\s*([^,]+)\s*,\s*INTERVAL\s*\?\s+(SECOND|MINUTE|HOUR|DAY|WEEK)\s*\)/i',
            '($1 - (? * INTERVAL \'1 $2\'))', $sql) ?? $sql;
        $sql = preg_replace('/\bTIMESTAMPDIFF\(\s*SECOND\s*,\s*([^,]+)\s*,\s*([^\)]+)\)/i', 'EXTRACT(EPOCH FROM ($2 - $1))::bigint', $sql) ?? $sql;
        $sql = preg_replace('/\bYEARWEEK\(\s*([^,]+)\s*,\s*3\s*\)/i', "TO_CHAR($1, 'IYYYIW')", $sql) ?? $sql;

        // PostgreSQL's conflict clause replaces MySQL's INSERT IGNORE.
        if (preg_match('/^\s*INSERT\s+IGNORE\s+INTO\s+/i', $sql)) {
            $sql = preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\s+/i', 'INSERT INTO ', $sql) ?? $sql;
            if (!preg_match('/\bON\s+CONFLICT\b/i', $sql)) $sql = rtrim($sql, " \t\n;") . ' ON CONFLICT DO NOTHING';
        }

        // MySQL VALUES(col) in upsert clauses maps to PostgreSQL EXCLUDED.col.
        $sql = preg_replace('/\bVALUES\s*\(\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\)/i', 'EXCLUDED.$1', $sql) ?? $sql;
        $sql = preg_replace('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i', 'ON CONFLICT DO UPDATE SET', $sql) ?? $sql;
        return $sql;
    }

    private static function intervalIso(int $n, string $unit): string
    {
        return match ($unit) {
            'SECOND' => 'T' . $n . 'S', 'MINUTE' => 'T' . $n . 'M', 'HOUR' => 'T' . $n . 'H',
            'DAY' => $n . 'D', 'WEEK' => ($n * 7) . 'D', 'MONTH' => $n . 'M', 'YEAR' => $n . 'Y', default => $n . 'D'
        };
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::translate($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $query = self::translate($query);
        if ($fetchMode === null) return parent::query($query);
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec(self::translate($statement));
    }

    public function lastInsertId(?string $name = null): string|false
    {
        if ($name !== null) return parent::lastInsertId($name);
        try { return (string)$this->query("SELECT LASTVAL()")->fetchColumn(); }
        catch (Throwable) { return parent::lastInsertId(); }
    }
}
