<?php

declare(strict_types=1);

/**
 * Builds resources/pagination.json from the official REST v2 spec: for every
 * paginated list operation (has page_token), which recovery strategy is legal
 * if the server stops returning next_page_token mid-listing:
 *   - id_keyset:   a filter on `id` (or `<entity>_id`, e.g. listContacts' `contact_id`) supports ">"
 *                  AND order_by supports `id`; `keyset_field` names that filter
 *   - time_window: a since/start time filter exists (needs de-duplication)
 *   - none:        the listing cannot be resumed safely
 */

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

$spec = Yaml::parseFile(__DIR__ . '/../resources/keap-rest-v2.swagger.yml');

/** @return array<string, mixed> */
$resolve = static function (array $node) use ($spec): array {
    while (isset($node['$ref'])) {
        $name = substr($node['$ref'], strlen('#/components/schemas/'));
        $node = $spec['components']['schemas'][$name];
    }
    return $node;
};

$ops = [];
foreach ($spec['paths'] as $path => $item) {
    $get = $item['get'] ?? null;
    if (!is_array($get)) {
        continue;
    }
    $params = [];
    foreach ($get['parameters'] ?? [] as $p) {
        $params[$p['name']] = $p;
    }
    if (!isset($params['page_token'])) {
        continue;
    }
    $filter = (string) ($params['filter']['description'] ?? '');
    $orderBy = (string) ($params['order_by']['description'] ?? '');
    preg_match_all('/^\s*-\s*`([a-z_]+)`/m', $orderBy, $m);
    $orderFields = $m[1];
    $keysetField = null;
    if (preg_match('/`id`\s*-\s*Allowable operators:[^\n]*">"/', $filter) === 1) {
        $keysetField = 'id';
    } elseif (preg_match('/^\s*-\s*\(String\)\s*`([a-z]+_id)`[^\n]*(?:`>`|">")/m', $filter, $k) === 1
        && $k[1] === (string) preg_replace('/s$/', '', basename($path)) . '_id') {
        // only when the filter is the listed entity's own id (contacts -> contact_id); listReferrals'
        // contact_id is the referred contact, so ordering by id and seeking on it would skip rows
        $keysetField = $k[1];
    }
    $idRange = $keysetField !== null;
    preg_match_all('/`([a-z_]*(?:since|start)[a-z_]*)`/', $filter, $t);
    $timeFilters = array_values(array_unique($t[1]));

    $schema = $resolve($get['responses']['200']['content']['application/json']['schema'] ?? []);
    $itemsKey = null;
    foreach ($schema['properties'] ?? [] as $prop => $def) {
        if (($def['type'] ?? null) === 'array') {
            $itemsKey = $prop;
            break;
        }
    }
    $strategy = ($idRange && in_array('id', $orderFields, true)) ? 'id_keyset' : ($timeFilters !== [] ? 'time_window' : 'none');
    $max = $params['page_size']['schema']['maximum'] ?? null;
    $ops[$get['operationId']] = [
        'operationId' => $get['operationId'],
        'path' => $path,
        'items_key' => $itemsKey,
        'strategy' => $strategy,
        'keyset_field' => $strategy === 'id_keyset' ? $keysetField : null,
        'order_by' => $orderFields,
        'time_filters' => $timeFilters,
        'max_page_size' => is_int($max) ? $max : null,
    ];
}
ksort($ops);
file_put_contents(__DIR__ . '/../resources/pagination.json', json_encode(array_values($ops), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$counts = array_count_values(array_column($ops, 'strategy'));
ksort($counts);
fwrite(STDOUT, count($ops) . ' paginated list operations ' . json_encode($counts) . "\n");
