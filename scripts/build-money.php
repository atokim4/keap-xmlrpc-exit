<?php

declare(strict_types=1);

/**
 * Builds resources/money-fields.json: every money-valued property in the official
 * REST v2 spec and the representation it uses there.
 *   decimal         number/double in major units (19.99)
 *   minor_units     int64 in the currency's smallest unit (1999)
 *   currency_value  {amount: <minor units>, currency_code, formatted_amount}
 *   decimal_string  "19.99"
 */

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

$specFile = __DIR__ . '/../resources/keap-rest-v2.swagger.yml';
$spec = Yaml::parseFile($specFile);
$money = '/(price|total|amount|cost|paid|owed|balance|refund|subtotal|fee)/i';
$notMoney = '/(cycle|count|percent|rate|_ids?$|type|date|time|name|description|code|status|enabled|applied|kind|method|label|level|formatted)/i';

$fields = [];
foreach ($spec['components']['schemas'] as $schema => $def) {
    foreach ($def['properties'] ?? [] as $prop => $p) {
        if (preg_match($money, $prop) !== 1 || preg_match($notMoney, $prop) === 1) {
            continue;
        }
        $ref = isset($p['$ref']) ? substr($p['$ref'], strlen('#/components/schemas/')) : null;
        $type = $p['type'] ?? null;
        $kind = match (true) {
            $ref !== null && str_starts_with($ref, 'CurrencyValue') => 'currency_value',
            $type === 'integer' && preg_match('/smallest/i', (string) ($p['description'] ?? '')) === 1 => 'minor_units',
            $type === 'number' => 'decimal',
            $type === 'string' => 'decimal_string',
            default => null,
        };
        if ($kind === null || ($schema === 'CurrencyValue' || str_starts_with($schema, 'CurrencyValue_'))) {
            continue;
        }
        $fields[$schema . '.' . $prop] = $kind;
    }
}
ksort($fields);
file_put_contents(__DIR__ . '/../resources/money-fields.json', json_encode([
    'spec_sha256' => hash_file('sha256', $specFile),
    'fields' => $fields,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$counts = array_count_values($fields);
ksort($counts);
fwrite(STDOUT, count($fields) . ' money fields ' . json_encode($counts) . "\n");
