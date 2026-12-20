<?php

declare(strict_types=1);

namespace KeapExit\Tests\Parity;

use KeapExit\Http\CurlTransport;
use KeapExit\Rest\Credentials;
use KeapExit\Rest\RestClient;
use KeapExit\Shim\Context;
use KeapExit\Shim\Infusionsoft as Shim;
use KeapExit\Tests\Stub\StubServer;

/**
 * Runs every scenario twice on one stub server (state reset in between):
 * legacy infusionsoft/php-sdk -> XML-RPC stub, then the shim -> REST v2 stub.
 * Dates are compared as "<date>" (the two stubs have different clocks); faults by their legacy code.
 */
final class ParityRunner
{
    public function __construct(private readonly StubServer $server)
    {
    }

    /**
     * @return list<array{name: string, kind: string, methods: list<string>, status: string, legacy: mixed, shim: mixed, rest_calls: int, stub_errors: list<mixed>}>
     */
    public function runAll(): array
    {
        $out = [];
        foreach (Scenarios::all() as $scenario) {
            $out[] = $this->run($scenario);
        }
        return $out;
    }

    /**
     * @return array{name: string, kind: string, methods: list<string>, status: string, legacy: mixed, shim: mixed, rest_calls: int, stub_errors: list<mixed>}
     */
    public function run(Scenario $scenario): array
    {
        $this->server->reset();
        $legacy = new \Infusionsoft\Infusionsoft(['apikey' => 'parity-legacy-key']);
        $legacy->setUrl($this->server->xmlRpcUrl());
        if ($scenario->seedLegacy !== null) {
            ($scenario->seedLegacy)($legacy);
        }
        $legacyResult = self::capture(static fn (): mixed => ($scenario->run)($legacy));

        $this->server->reset();
        $rest = new RestClient(new CurlTransport(5, 2), Credentials::accessToken('parity-token'), $this->server->baseUrl(), sleep: static function (float $s): void {
        });
        $shim = new Shim(new Context($rest));
        if ($scenario->seedRest !== null) {
            ($scenario->seedRest)($rest, $shim);
        }
        $before = count($rest->log());
        $shimResult = self::capture(static fn (): mixed => ($scenario->run)($shim));
        $state = $this->server->state();
        $stubErrors = array_values(array_merge((array) ($state['stub_bugs'] ?? []), (array) ($state['request_errors'] ?? [])));

        $legacyFailed = is_array($legacyResult) && isset($legacyResult['__fault']);
        $status = match (true) {
            $stubErrors !== [] => 'stub-error',
            $scenario->kind === 'fault' && !$legacyFailed => 'baseline-did-not-fault',
            $scenario->kind !== 'fault' && $legacyFailed => 'baseline-failed',
            $legacyResult === $shimResult => 'parity',
            default => 'mismatch',
        };
        return [
            'name' => $scenario->name,
            'kind' => $scenario->kind,
            'methods' => $scenario->methods,
            'status' => $status,
            'legacy' => $legacyResult,
            'shim' => $shimResult,
            'rest_calls' => count($rest->log()) - $before,
            'stub_errors' => $stubErrors,
        ];
    }

    private static function capture(\Closure $call): mixed
    {
        try {
            return self::normalize($call());
        } catch (\Throwable $e) {
            $code = preg_match('/\[([A-Za-z]+)\]/', $e->getMessage(), $m) === 1 ? $m[1] : $e::class;
            return ['__fault' => $code];
        }
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return '<date>';
        }
        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }
        return $value;
    }
}
