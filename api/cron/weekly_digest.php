<?php
declare(strict_types=1);
/**
 * Job digest emails. Seekers choose instant / daily / weekly / off in Profile → Email settings.
 *   0 8 * * 1  php /var/www/api/cron/weekly_digest.php weekly
 *   0 8 * * *  php /var/www/api/cron/weekly_digest.php daily
 * Each digest lists up to 10 active jobs from the period that score >= the match threshold; users with no matches get nothing.
 * Dedupe keys (digest:<period>:<user>) make a re-run safe.
 */
require __DIR__ . '/_cli.php';

$freq = in_array($argv[1] ?? 'weekly', ['daily', 'weekly'], true) ? $argv[1] : 'weekly';

cron_run('digest_' . $freq, function () use ($freq) {
    if (Settings::get('enable_weekly_digest', '1') !== '1' || Settings::get('enable_recommendations', '1') !== '1') return 'disabled in settings';
    $days = $freq === 'daily' ? 1 : 7;
    $period = $freq === 'daily' ? date('Y-m-d') : date('o-\WW');
    $jobs = db()->query("SELECT j.id, j.title, j.description, j.location, COALESCE(NULLIF(u.company_name,''), u.name) AS company, c.name AS category
        FROM jobs j JOIN users u ON u.id = j.employer_id JOIN categories c ON c.id = j.category_id
        WHERE j.status = 'active' AND j.created_at >= DATE_SUB(NOW(), INTERVAL $days DAY) ORDER BY j.created_at DESC LIMIT 300")->fetchAll();
    if (!$jobs) return 'no new jobs';
    $users = db()->prepare("SELECT id, skills, bio FROM users WHERE role='seeker' AND suspended=0 AND email_bounced=0 AND email_verified=1
        AND digest_frequency = ? AND ((skills IS NOT NULL AND skills <> '') OR (bio IS NOT NULL AND bio <> ''))");
    $users->execute([$freq]);
    $threshold = MatchService::threshold();
    $sent = 0;
    foreach ($users as $u) {
        $hits = [];
        foreach ($jobs as $j) {
            $m = MatchService::score($u['skills'], $j['title'], $j['description'], (string)$j['category'], (string)($u['bio'] ?? ''));
            if ($m['score'] >= $threshold) $hits[] = ['id' => $j['id'], 'title' => $j['title'], 'company' => $j['company'], 'location' => $j['location'], 'score' => $m['score']];
        }
        if (!$hits) continue;
        usort($hits, fn($a, $b) => $b['score'] <=> $a['score']);
        EventBus::emit('job.weekly_digest', ['user_id' => (int)$u['id'], 'jobs' => array_slice($hits, 0, 10), 'period' => "$freq:$period"]);
        $sent++;
    }
    return "queued $sent digest(s)";
});
