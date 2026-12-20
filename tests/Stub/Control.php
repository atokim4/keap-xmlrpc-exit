<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

/**
 * Test-only control surface: reset state, seed rows, queue faults, read the request log.
 */
final class Control
{
    public function __construct(private readonly string $stateFile)
    {
    }

    public function handle(string $method, string $action, string $body): StubResponse
    {
        $payload = $body === '' ? [] : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            return StubResponse::error(400, 'control payload must be an object');
        }
        return StubState::transaction($this->stateFile, static function (StubState $state) use ($method, $action, $payload): StubResponse {
            switch ($method . ' ' . $action) {
                case 'POST reset':
                    $state->data = [];
                    return StubResponse::json(200, ['ok' => true]);
                case 'POST seed':
                    // {"table": "contacts", "rows": [{"id": "1", ...}], "seq": 1}
                    $table = (string) ($payload['table'] ?? '');
                    $max = 0;
                    foreach ((array) ($payload['rows'] ?? []) as $row) {
                        if (!is_array($row) || !isset($row['id']) && !isset($row['Id'])) {
                            return StubResponse::error(400, 'every seeded row needs an id');
                        }
                        $id = (string) ($row['id'] ?? $row['Id']);
                        $state->put($table, $id, $row);
                        $max = max($max, (int) $id);
                    }
                    $seqName = str_starts_with($table, 'xmlrpc.') ? $table : $table;
                    if ($max > 0 && (int) ($state->data['seq'][$seqName] ?? 0) < $max) {
                        $state->data['seq'][$seqName] = $max;
                    }
                    return StubResponse::json(200, ['ok' => true]);
                case 'POST fault':
                    // {"op": "listOrders", "status": 429, "retry_after": "0", "times": 1} or {"op": "...", "kind": "drop_next_page_token"}
                    if (!is_string($payload['op'] ?? null)) {
                        return StubResponse::error(400, 'fault needs op');
                    }
                    $state->data['faults'][] = $payload;
                    return StubResponse::json(200, ['ok' => true]);
                case 'GET state':
                    return StubResponse::json(200, (object) $state->data);
                default:
                    return StubResponse::error(404, 'unknown control action ' . $method . ' ' . $action, 'NOT_FOUND');
            }
        });
    }
}
