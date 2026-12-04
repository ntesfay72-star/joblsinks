<?php
declare(strict_types=1);
require_once __DIR__ . '/config/PgCompatPDO.php';
$cases = [
    ["SELECT NOW(), CURDATE(), IFNULL(a, 0)", "SELECT CURRENT_TIMESTAMP, CURRENT_DATE, COALESCE(a, 0)"],
    ["SELECT DATE_SUB(NOW(), INTERVAL 3 DAY)", "SELECT (CURRENT_TIMESTAMP - INTERVAL 'P3D')"],
    ["SELECT DATE_ADD(NOW(), INTERVAL ? SECOND)", "SELECT (CURRENT_TIMESTAMP + (? * INTERVAL '1 SECOND'))"],
    ["INSERT IGNORE INTO saved_jobs (user_id, job_id) VALUES (?,?)", "INSERT INTO saved_jobs (user_id, job_id) VALUES (?,?) ON CONFLICT DO NOTHING"],
];
foreach ($cases as [$input, $expected]) {
    $actual = PgCompatPDO::translate($input);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL\n expected: $expected\n actual:   $actual\n");
        exit(1);
    }
}
echo count($cases) . " SQL compatibility smoke tests passed.\n";
