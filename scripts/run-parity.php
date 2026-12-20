<?php

declare(strict_types=1);

/**
 * Runs the parity suite (tests/Parity/Scenarios.php) and writes resources/parity.json:
 * legacy infusionsoft/php-sdk 1.6.8 -> XML-RPC stub vs shim -> REST v2 stub, per scenario.
 */

require __DIR__ . '/../vendor/autoload.php';

use KeapExit\Tests\Parity\ParityRunner;
use KeapExit\Tests\Stub\StubServer;

$server = StubServer::start();
try {
    $rows = (new ParityRunner($server))->runAll();
} finally {
    $server->stop();
}
$summary = array_count_values(array_column($rows, 'status')) + ['parity' => 0];
$methods = [];
foreach ($rows as $row) {
    foreach ($row['methods'] as $method) {
        $methods[$method] ??= ['scenarios' => 0, 'parity' => 0];
        $methods[$method]['scenarios']++;
        $methods[$method]['parity'] += $row['status'] === 'parity' ? 1 : 0;
    }
}
ksort($methods);
$out = [
    'generated_by' => 'scripts/run-parity.php',
    'baseline' => 'infusionsoft/php-sdk ' . (\Composer\InstalledVersions::getPrettyVersion('infusionsoft/php-sdk') ?? '?') . ' (unmodified) -> XML-RPC stub',
    'shim' => 'KeapExit\\Shim\\Infusionsoft -> REST v2 stub validated against the official spec and keap/keap-sdk ' . (\Composer\InstalledVersions::getPrettyVersion('keap/keap-sdk') ?? '?'),
    'summary' => $summary + ['scenarios' => count($rows), 'by_kind' => array_count_values(array_column($rows, 'kind'))],
    'methods' => $methods,
    'scenarios' => array_map(static fn (array $r): array => ['name' => $r['name'], 'kind' => $r['kind'], 'methods' => $r['methods'], 'status' => $r['status'], 'rest_calls' => $r['rest_calls'],
        'result' => $r['status'] === 'parity' ? $r['legacy'] : ['legacy' => $r['legacy'], 'shim' => $r['shim'], 'stub_errors' => $r['stub_errors']]], $rows),
];
file_put_contents(__DIR__ . '/../resources/parity.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n");
fwrite(STDOUT, json_encode($out['summary']) . "\n");
foreach ($rows as $r) {
    if ($r['status'] !== 'parity') {
        fwrite(STDOUT, '  ' . $r['status'] . ': ' . $r['name'] . "\n    legacy " . json_encode($r['legacy']) . "\n    shim   " . json_encode($r['shim']) . ($r['stub_errors'] !== [] ? "\n    stub   " . json_encode($r['stub_errors']) : '') . "\n");
    }
}
exit(count(array_filter($rows, static fn (array $r): bool => $r['status'] !== 'parity')) === 0 ? 0 : 1);
