<?php

declare(strict_types=1);

/**
 * Builds resources/xmlrpc-catalog.json: every Keap XML-RPC method exposed by
 * Keap's own legacy PHP clients, with the client-side aliases that send it.
 *
 * Usage: php scripts/build-catalog.php <infusionsoft-php src/Infusionsoft/Api dir> <PHP-iSDK isdk.php> <sdk version label>
 *
 * Sources are read as text with the PHP tokenizer; nothing is included or executed.
 */

if ($argc !== 4) {
    fwrite(STDERR, "usage: php scripts/build-catalog.php <Api dir> <isdk.php> <sdk version>\n");
    exit(2);
}
[$_, $apiDir, $isdkFile, $sdkVersion] = $argv;

/**
 * @return list<array{function: string, method: string, line: int}>
 */
function scanCalls(string $file, string $callPattern): array
{
    $found = [];
    $tokens = token_get_all((string) file_get_contents($file));
    $function = null;
    $expectName = false;
    foreach ($tokens as $i => $token) {
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] === T_FUNCTION) {
            $expectName = true;
            continue;
        }
        if ($expectName && $token[0] === T_STRING) {
            $function = $token[1];
            $expectName = false;
            continue;
        }
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING && $function !== null) {
            $literal = substr($token[1], 1, -1);
            if (preg_match('/^[A-Z][A-Za-z]+Service\.[a-zA-Z]+$/', $literal) !== 1) {
                continue;
            }
            // the literal must be the first argument of the client call
            for ($j = $i - 1; $j > 0; $j--) {
                if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE], true)) {
                    continue;
                }
                break;
            }
            if ($tokens[$j] !== '(' || !is_array($tokens[$j - 1]) || preg_match($callPattern, $tokens[$j - 1][1]) !== 1) {
                continue;
            }
            $found[] = ['function' => $function, 'method' => $literal, 'line' => $token[2]];
        }
    }
    return $found;
}

$catalog = [];
$add = static function (string $method, string $client, string $alias, string $source) use (&$catalog): void {
    [$service, $name] = explode('.', $method, 2);
    $catalog[$method] ??= ['method' => $method, 'service' => $service, 'name' => $name, 'aliases' => []];
    $catalog[$method]['aliases'][] = ['client' => $client, 'call' => $alias, 'source' => $source];
};

$files = glob(rtrim($apiDir, '/') . '/*Service.php') ?: [];
sort($files);
foreach ($files as $file) {
    $class = basename($file, '.php');
    foreach (scanCalls($file, '/^request$/') as $call) {
        $add($call['method'], 'infusionsoft/php-sdk', $class . '::' . $call['function'],
            sprintf('infusionsoft/php-sdk %s src/Infusionsoft/Api/%s.php:%d', $sdkVersion, $class, $call['line']));
    }
}
foreach (scanCalls($isdkFile, '/^methodCaller$/') as $call) {
    $add($call['method'], 'isdk', 'iSDK::' . $call['function'],
        sprintf('PHP-iSDK src/isdk.php:%d', $call['line']));
}

ksort($catalog);
$out = [
    'generated_by' => 'scripts/build-catalog.php',
    'sources' => ['infusionsoft/php-sdk ' . $sdkVersion, 'PHP-iSDK (Infusionsoft, src/isdk.php)'],
    'methods' => array_values($catalog),
];
file_put_contents(__DIR__ . '/../resources/xmlrpc-catalog.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDOUT, count($catalog) . " XML-RPC methods\n");
