<?php
declare(strict_types=1);

/** Median of each metric per scenario and tool over the JSON lines of the files given, as Markdown tables. */
$rows = [];
foreach (array_slice($argv, 1) as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $r = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        foreach ($r as $metric => $value) {
            if (is_int($value) || is_float($value)) {
                $rows[$r['scenario'] ?? basename($file, '.jsonl')][$r['tool']][$metric][] = $value;
            }
        }
    }
}
$median = static function (array $v): float {
    sort($v);
    $n = count($v);
    return $n % 2 === 1 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
};
foreach ($rows as $scenario => $tools) {
    $names = array_keys($tools);
    $n = count(reset($tools)[array_key_first(reset($tools))]);
    echo "\n### $scenario (median of $n)\n\n| | " . implode(' | ', $names) . " |\n|---|" . str_repeat('---:|', count($names)) . "\n";
    foreach (array_keys(reset($tools)) as $metric) {
        echo "| $metric | " . implode(' | ', array_map(static fn ($t) => round($median($tools[$t][$metric] ?? [0]), 2), $names)) . " |\n";
    }
}
