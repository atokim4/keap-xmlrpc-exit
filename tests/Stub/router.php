<?php

declare(strict_types=1);

/**
 * php -S entry point:  KEAP_STUB_STATE=/tmp/state.json php -S 127.0.0.1:8099 tests/Stub/router.php
 *   /crm/rest/v2/...   REST v2 stub (spec-routed, schema-validated)
 *   /crm/xmlrpc/v1     XML-RPC baseline stub
 *   /__stub/reset | /__stub/seed | /__stub/fault | /__stub/state   test control
 */

use KeapExit\Tests\Stub\Control;
use KeapExit\Tests\Stub\RestV2Stub;
use KeapExit\Tests\Stub\StubResponse;
use KeapExit\Tests\Stub\XmlRpcStub;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$stateFile = getenv('KEAP_STUB_STATE');
if (!is_string($stateFile) || $stateFile === '') {
    http_response_code(500);
    echo 'KEAP_STUB_STATE not set';
    return true;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = (string) parse_url($uri, PHP_URL_PATH);
$body = (string) file_get_contents('php://input');
$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = (string) $value;
    }
}

try {
    if (str_starts_with($path, '/__stub/')) {
        $response = (new Control($stateFile))->handle($method, substr($path, 8), $body);
    } elseif ($path === '/crm/xmlrpc/v1' || $path === '/crm/xmlrpc') {
        $response = $method === 'POST'
            ? (new XmlRpcStub($stateFile))->handle($body, $headers)
            : new StubResponse(405, 'XML-RPC needs POST');
    } else {
        $response = RestV2Stub::fromSpecFile($stateFile)->handle($method, $uri, $headers, $body);
    }
} catch (\Throwable $e) {
    $response = StubResponse::error(500, 'STUB CRASH: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), 'INTERNAL');
}

http_response_code($response->status);
foreach ($response->headers as $name => $value) {
    header($name . ': ' . $value);
}
echo $response->body;
return true;
