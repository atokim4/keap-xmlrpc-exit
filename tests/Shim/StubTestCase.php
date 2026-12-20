<?php

declare(strict_types=1);

namespace KeapExit\Tests\Shim;

use KeapExit\Http\CurlTransport;
use KeapExit\Rest\Credentials;
use KeapExit\Rest\EndpointCatalog;
use KeapExit\Rest\RestClient;
use KeapExit\Shim\Context;
use KeapExit\Shim\Infusionsoft;
use KeapExit\Tests\Stub\StubServer;
use PHPUnit\Framework\TestCase;

/**
 * Runs the shim against the spec-validated REST v2 stub. After every test the stub must report
 * no spec-invalid request from the shim and no spec-invalid response of its own.
 */
abstract class StubTestCase extends TestCase
{
    protected static StubServer $server;

    public static function setUpBeforeClass(): void
    {
        static::$server = StubServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        static::$server->stop();
    }

    protected function setUp(): void
    {
        static::$server->reset();
    }

    protected function assertPostConditions(): void
    {
        $state = static::$server->state();
        self::assertSame([], $state['stub_bugs'] ?? [], 'stub produced a spec-invalid response');
        self::assertSame([], $state['request_errors'] ?? [], 'shim sent a request the spec rejects');
    }

    protected function rest(): RestClient
    {
        return new RestClient(new CurlTransport(5, 2), Credentials::accessToken('stub-token'), static::$server->baseUrl(), sleep: static function (float $s): void {
        });
    }

    protected function shim(int $maxScan = 50_000, int $pageSize = 1000): Infusionsoft
    {
        return new Infusionsoft(new Context($this->rest(), new EndpointCatalog(), maxScan: $maxScan, pageSize: $pageSize));
    }

    /**
     * REST calls the stub served since the last reset (op + query), for "how many calls" assertions.
     *
     * @return list<array{op: string, query: array<string, string>}>
     */
    protected function restLog(): array
    {
        $out = [];
        foreach (static::$server->state()['log'] ?? [] as $entry) {
            if (is_array($entry) && ($entry['api'] ?? null) === 'rest') {
                $out[] = ['op' => (string) $entry['op'], 'query' => is_array($entry['query'] ?? null) ? $entry['query'] : []];
            }
        }
        return $out;
    }
}
