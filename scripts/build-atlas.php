<?php

declare(strict_types=1);

// Regenerates resources/atlas.json and resources/atlas.csv (with parity verdicts from
// resources/parity.json, see scripts/run-parity.php); exits 1 on any validation error.
require dirname(__DIR__) . '/vendor/autoload.php';

$dir = dirname(__DIR__) . '/resources';
$parity = is_file($dir . '/parity.json') ? json_decode((string) file_get_contents($dir . '/parity.json'), true, 512, JSON_THROW_ON_ERROR) : null;
$atlas = KeapExit\Atlas\AtlasBuilder::fromResources()->buildPublished(is_array($parity) ? $parity : null);
if ($atlas['errors'] !== []) {
    fwrite(STDERR, implode("\n", $atlas['errors']) . "\n");
    exit(1);
}
$json = json_encode(['generated_by' => 'scripts/build-atlas.php', 'summary' => $atlas['summary'], 'methods' => $atlas['methods'], 'tables' => $atlas['tables']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
file_put_contents($dir . '/atlas.json', $json . "\n");
file_put_contents($dir . '/atlas.csv', KeapExit\Atlas\AtlasBuilder::toCsv($atlas['methods']));
fwrite(STDOUT, json_encode($atlas['summary']) . ', tables: ' . count($atlas['tables']) . "\n");
