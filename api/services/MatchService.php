<?php
declare(strict_types=1);

/**
 * Skill/job matching. score = 100 * matched / min(#skills, 5), capped at 100:
 * a seeker with 5+ skills needs 4 of them in the job text for 80%; with 3 skills, 3 matches = 100%.
 */
final class MatchService
{
    public static function skills(?string $csv): array
    {
        $out = [];
        foreach (preg_split('/[,;\n]+/', (string)$csv) ?: [] as $s) {
            $s = trim($s);
            if (mb_strlen($s) >= 2) $out[mb_strtolower($s)] = $s;
        }
        return array_slice($out, 0, 12, true);
    }

    /** @return array{score:int,reason:string,matched:list<string>} */
    public static function score(?string $skillsCsv, string $title, string $description, string $category = '', string $profileContext = ''): array
    {
        $skills = self::skills($skillsCsv);
        $hay = mb_strtolower("$title $description $category");
        $matched = [];
        foreach ($skills as $low => $orig) {
            $hit = mb_strlen($low) <= 3
                ? (bool)preg_match('/(?<![\p{L}\p{N}])' . preg_quote($low, '/') . '(?![\p{L}\p{N}])/u', $hay)
                : str_contains($hay, $low);
            if ($hit) $matched[] = $orig;
        }

        // Profile bio/description contributes only meaningful, non-generic terms.
        $stop = array_flip(['with','from','that','this','have','has','and','the','for','are','was','will','your','you','our','their','about','into','over','under','work','working','years','year','experience','experienced','professional','looking','seeking','ability','skills','good','strong','team','job','role','responsible','responsibility']);
        $contextTerms = [];
        foreach (preg_split('/[^\p{L}\p{N}+#.]+/u', mb_strtolower($profileContext)) ?: [] as $term) {
            $term = trim($term, '.');
            if (mb_strlen($term) >= 4 && !isset($stop[$term])) $contextTerms[$term] = true;
        }
        $contextTerms = array_slice(array_keys($contextTerms), 0, 20);
        $contextHits = [];
        foreach ($contextTerms as $term) if (str_contains($hay, $term)) $contextHits[] = $term;

        $skillScore = $skills ? 100 * count($matched) / max(1, min(count($skills), 5)) : 0;
        $contextScore = $contextTerms ? 100 * count($contextHits) / count($contextTerms) : 0;
        $score = $skills
            ? (int)min(100, round($skillScore * 0.8 + $contextScore * 0.2))
            : (int)min(100, round($contextScore * 0.65));
        $reasons = array_merge($matched, array_slice($contextHits, 0, max(0, 5 - count($matched))));
        return ['score' => $score, 'reason' => implode(', ', array_slice(array_unique($reasons), 0, 5)), 'matched' => array_values(array_unique($reasons))];
    }

    public static function threshold(): int
    {
        return max(1, min(100, (int)Settings::get('match_threshold', '70')));
    }
}
