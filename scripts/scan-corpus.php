<?php

declare(strict_types=1);

/**
 * Census helper: run keap-doctor over many project directories and print one JSON line per project.
 *
 *   php scripts/scan-corpus.php <file with one directory per line> > scan.jsonl
 */

use KeapExit\Doctor\MethodIndex;
use KeapExit\Doctor\ProjectScanner;

require dirname(__DIR__) . '/vendor/autoload.php';

$list = $argv[1] ?? null;
if ($list === null || !is_file($list)) {
    fwrite(STDERR, "usage: php scripts/scan-corpus.php <dir-list-file>\n");
    exit(2);
}
$scanner = new ProjectScanner(MethodIndex::fromPackage());
foreach (file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $dir) {
    $report = $scanner->scan($dir);
    $groups = $report->groups();
    echo json_encode([
        'dir' => basename($dir),
        'verdict' => $report->verdict(),
        'call_sites' => count($report->findings),
        'call_sites_outside_tests' => count(array_filter($report->findings, static fn ($f): bool => !$f->inTests)),
        'services' => $report->services(),
        'methods' => array_map(static fn (array $g): string => $g['method'], $groups),
        'methods_outside_tests' => array_values(array_unique(array_map(static fn ($f): string => $f->method, array_filter($report->findings, static fn ($f): bool => !$f->inTests)))),
        'tables' => array_values(array_unique(array_filter(array_map(static fn (array $g): ?string => $g['table'], $groups)))),
        'status_counts' => $report->statusCounts(),
        'auth' => $report->authKinds(),
        'clients' => $report->clients,
        'via' => array_count_values(array_map(static fn ($f): string => $f->via, $report->findings)),
        'sdk_files' => count($report->sdkFiles),
        'effort' => $report->effort(),
        'files_scanned' => $report->filesScanned,
    ], JSON_UNESCAPED_SLASHES) . "\n";
}
