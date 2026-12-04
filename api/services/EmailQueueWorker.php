<?php
declare(strict_types=1);

/**
 * Pulls due emails from email_queue in batches and sends them.
 * Two workers can run at once: rows are claimed with SELECT ... FOR UPDATE SKIP LOCKED.
 */
final class EmailQueueWorker
{
    /** Run for up to $maxSeconds (so 2s/8s/30s retry back-offs are honoured inside one cron minute). */
    public static function run(int $batch = 50, int $maxSeconds = 50): array
    {
        $stats = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'bounced' => 0, 'skipped' => 0, 'throttled' => false];
        self::recoverStale();
        $deadline = time() + $maxSeconds;
        while (true) {
            $n = self::processBatch($batch, null, $stats);
            if ($n === null) break;                       // global / daily limit reached
            if (time() >= $deadline) break;
            if ($n === 0) {
                if (!self::hasDue(max(0, $deadline - time()))) break;
                sleep(2);
            }
        }
        return $stats;
    }

    /** Used by MAIL_SYNC=1 (development): send specific rows right now. */
    public static function processIds(array $ids): void
    {
        $stats = [];
        try { self::processBatch(max(1, count($ids)), array_map('intval', $ids), $stats); }
        catch (\Throwable $e) { error_log('processIds: ' . $e->getMessage()); }
    }

    private static function recoverStale(): void
    {
        db()->exec("UPDATE email_queue SET status='pending' WHERE status='processing' AND scheduled_at < (NOW() - INTERVAL 10 MINUTE)");
    }

    private static function hasDue(int $window): bool
    {
        $s = db()->prepare("SELECT 1 FROM email_queue WHERE status='pending' AND scheduled_at <= DATE_ADD(NOW(), INTERVAL ? SECOND) LIMIT 1");
        $s->execute([$window]);
        return (bool)$s->fetchColumn();
    }

    /** @return int|null rows handled; null = stop (limit reached) */
    private static function processBatch(int $batch, ?array $ids, array &$stats): ?int
    {
        $pdo = db();
        $batch = max(1, min(200, $batch));
        $where = $ids ? 'AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : '';
        $pdo->beginTransaction();
        try {
            $sel = $pdo->prepare("SELECT id FROM email_queue WHERE status='pending' AND scheduled_at <= NOW() $where
                                  ORDER BY (template LIKE 'auth.%') DESC, scheduled_at ASC, id ASC LIMIT $batch FOR UPDATE SKIP LOCKED");
            $sel->execute($ids ?: []);
            $claimed = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN));
            if ($claimed) {
                $in = implode(',', $claimed);
                $pdo->exec("UPDATE email_queue SET status='processing', scheduled_at=NOW() WHERE id IN ($in)");
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if (!$claimed) return 0;

        $rows = $pdo->query('SELECT * FROM email_queue WHERE id IN (' . implode(',', $claimed) . ') ORDER BY FIELD(id,' . implode(',', $claimed) . ')')->fetchAll();
        $sentThisMinute = EmailService::sentLastMinute();
        $sentToday = EmailService::sentToday();
        $handled = 0;
        foreach ($rows as $i => $row) {
            if ($sentToday >= EmailService::dailyLimit() || $sentThisMinute >= EmailService::perMinuteLimit()) {
                // hand the rest back untouched and stop; they go out in the next window / tomorrow
                $rest = array_map(fn($r) => (int)$r['id'], array_slice($rows, $i));
                $pdo->exec("UPDATE email_queue SET status='pending' WHERE id IN (" . implode(',', $rest) . ')');
                $stats['throttled'] = true;
                return null;
            }
            if (EmailService::userBlocked($row['user_id'] ? (int)$row['user_id'] : null, $row['template'])) {
                $pdo->prepare("UPDATE email_queue SET status='pending', scheduled_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE), last_error='per-user hourly limit' WHERE id=?")
                    ->execute([$row['id']]);
                continue;
            }
            $outcome = EmailService::processQueued($row);
            $stats[$outcome] = ($stats[$outcome] ?? 0) + 1;
            if ($outcome === 'sent') { $sentThisMinute++; $sentToday++; }
            $handled++;
        }
        return max($handled, 1); // claimed something: loop again immediately
    }
}
