<?php
// Fail when hand-written statement coverage (clover report) is under the threshold.
// Usage: php scripts/coverage_gate.php build/clover.xml 70
$xml = simplexml_load_file($argv[1] ?? 'build/clover.xml');
$metrics = $xml->project->metrics;
$pct = 100 * (int) $metrics['coveredstatements'] / max(1, (int) $metrics['statements']);
$min = (float) ($argv[2] ?? 70);
printf("hand-written statement coverage %.1f%% (minimum %.0f%%)\n", $pct, $min);
exit($pct < $min ? 1 : 0);
