<?php

declare(strict_types=1);

/**
 * Builds resources/xmlrpc-tables.json: legacy XML-RPC table => field names, read from the
 * `$tableFields` arrays of novaksolutions/infusionsoft-php-sdk (Infusionsoft/Generated/*.php).
 * Only names are extracted (facts about the legacy API), each with its source file:line.
 *
 * Usage: php scripts/build-tables.php <path to infusionsoft-php-sdk checkout> [commit/label]
 */

$root = $argv[1] ?? null;
$label = $argv[2] ?? 'novaksolutions/infusionsoft-php-sdk@master';
if ($root === null || !is_dir($root . '/Infusionsoft/Generated')) {
    fwrite(STDERR, "usage: php scripts/build-tables.php <sdk checkout>\n");
    exit(2);
}
$tables = [];
foreach (glob($root . '/Infusionsoft/Generated/*.php') ?: [] as $file) {
    $lines = file($file) ?: [];
    foreach ($lines as $i => $line) {
        if (preg_match('/\$tableFields\s*=\s*array\((.*)\);/', $line, $m) !== 1) {
            continue;
        }
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $f);
        $table = basename($file, '.php');
        if ($table === 'Base' || $f[1] === []) {
            continue;
        }
        $tables[$table] = ['fields' => $f[1], 'source' => $label . ' Infusionsoft/Generated/' . basename($file) . ':' . ($i + 1)];
    }
}
ksort($tables);
$out = ['generated_by' => 'scripts/build-tables.php', 'source' => $label, 'tables' => $tables];
file_put_contents(dirname(__DIR__) . '/resources/xmlrpc-tables.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, count($tables) . " tables\n");
