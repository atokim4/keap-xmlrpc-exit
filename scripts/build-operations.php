<?php

declare(strict_types=1);

/**
 * Indexes Keap's official REST v2 OpenAPI spec (resources/keap-rest-v2.swagger.yml,
 * copied unmodified from github.com/infusionsoft/keap-sdk sdks/v2/swagger.yml)
 * into resources/rest-v2-operations.json with the spec line of every operation.
 */

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

$specFile = __DIR__ . '/../resources/keap-rest-v2.swagger.yml';
$lines = file($specFile, FILE_IGNORE_NEW_LINES) ?: [];
$spec = Yaml::parseFile($specFile);

$lineOf = [];
foreach ($lines as $n => $line) {
    if (preg_match('/^\s+operationId:\s*(\S+)\s*$/', $line, $m) === 1) {
        $lineOf[$m[1]] = $n + 1;
    }
}

$ops = [];
foreach ($spec['paths'] as $path => $item) {
    foreach ($item as $verb => $op) {
        if (!is_array($op) || !isset($op['operationId'])) {
            continue;
        }
        $params = [];
        foreach ($op['parameters'] ?? [] as $p) {
            $params[] = $p['name'] . ':' . $p['in'];
        }
        $ops[$op['operationId']] = [
            'operationId' => $op['operationId'],
            'method' => strtoupper($verb),
            'path' => $path,
            'tag' => $op['tags'][0] ?? '',
            'summary' => $op['summary'] ?? '',
            'parameters' => $params,
            'deprecated' => (bool) ($op['deprecated'] ?? false),
            'spec_line' => $lineOf[$op['operationId']] ?? null,
        ];
    }
}
ksort($ops);
file_put_contents(__DIR__ . '/../resources/rest-v2-operations.json', json_encode([
    'spec' => 'infusionsoft/keap-sdk sdks/v2/swagger.yml (' . ($spec['info']['version'] ?? '?') . ')',
    'sha256' => hash_file('sha256', $specFile),
    'operations' => array_values($ops),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
file_put_contents(__DIR__ . '/../resources/keap-rest-v2.json', json_encode($spec, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n");
fwrite(STDOUT, count($ops) . " operations\n");
