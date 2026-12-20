<?php

declare(strict_types=1);

/**
 * R15: how often the official spec's own examples contradict the declared property type.
 * Walks components.schemas (properties at any depth, incl. allOf parts) of resources/keap-rest-v2.json.
 * Usage: php scripts/check-spec-types.php [--json]
 */

$spec = json_decode((string) file_get_contents(dirname(__DIR__) . '/resources/keap-rest-v2.json'), true, 512, JSON_THROW_ON_ERROR);
$typed = 0;
$conflicts = [];
$ids = ['total' => 0, 'string' => 0];

$walk = static function (array $schema, string $path) use (&$walk, &$typed, &$conflicts, &$ids): void {
    foreach ($schema['allOf'] ?? [] as $i => $part) {
        if (is_array($part)) {
            $walk($part, $path);
        }
    }
    if (isset($schema['items']) && is_array($schema['items'])) {
        $walk($schema['items'], $path . '[]');
    }
    foreach ($schema['properties'] ?? [] as $name => $prop) {
        if (!is_array($prop)) {
            continue;
        }
        $here = $path . '.' . $name;
        if ($name === 'id' && isset($prop['type'])) {
            $ids['total']++;
            $ids['string'] += $prop['type'] === 'string' ? 1 : 0;
        }
        if (isset($prop['type'], $prop['example']) && is_string($prop['type'])) {
            $typed++;
            $example = $prop['example'];
            $ok = match ($prop['type']) {
                'string' => is_string($example),
                'integer' => is_int($example),
                'number' => is_int($example) || is_float($example),
                'boolean' => is_bool($example),
                'array' => is_array($example) && array_is_list($example),
                'object' => is_array($example),
                default => true,
            };
            if (!$ok) {
                $conflicts[] = ['property' => $here, 'type' => $prop['type'], 'example_type' => get_debug_type($example)];
            }
        }
        $walk($prop, $here);
    }
};
foreach ($spec['components']['schemas'] as $name => $schema) {
    if (is_array($schema)) {
        $walk($schema, (string) $name);
    }
}
$byPair = [];
foreach ($conflicts as $c) {
    $key = $c['type'] . ' <- ' . $c['example_type'];
    $byPair[$key] = ($byPair[$key] ?? 0) + 1;
}
arsort($byPair);
$result = ['typed_with_example' => $typed, 'conflicting' => count($conflicts), 'by_pair' => $byPair, 'id_properties' => $ids];
if (in_array('--json', $argv, true)) {
    $result['conflicts'] = $conflicts;
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
