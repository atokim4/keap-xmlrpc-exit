<?php

declare(strict_types=1);

namespace KeapExit\Shim;

/**
 * Reads resources/atlas.json so methods the shim does not translate fail with the atlas verdict.
 */
final class AtlasNotes
{
    /** @var array<string, array{status: string, note: string, ops: list<string>}>|null */
    private static ?array $rows = null;

    /**
     * @return array{status: string, note: string, ops: list<string>}|null
     */
    public static function method(string $method): ?array
    {
        if (self::$rows === null) {
            self::$rows = [];
            $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/atlas.json'), true, 512, JSON_THROW_ON_ERROR);
            foreach (is_array($decoded) && is_array($decoded['methods'] ?? null) ? $decoded['methods'] : [] as $row) {
                if (!is_array($row) || !is_string($row['method'] ?? null)) {
                    continue;
                }
                $ops = [];
                foreach (is_array($row['rest'] ?? null) ? $row['rest'] : [] as $op) {
                    if (is_array($op) && is_string($op['operationId'] ?? null)) {
                        $ops[] = $op['operationId'];
                    }
                }
                self::$rows[$row['method']] = ['status' => is_string($row['status'] ?? null) ? $row['status'] : '', 'note' => is_string($row['note'] ?? null) ? $row['note'] : '', 'ops' => $ops];
            }
        }
        return self::$rows[$method] ?? null;
    }

    /**
     * The fault for a legacy method this shim does not implement.
     */
    public static function unsupported(string $method): ShimFault
    {
        $row = self::method($method);
        if ($row === null) {
            return ShimFault::notMapped($method, 'this XML-RPC method');
        }
        if ($row['status'] === 'none') {
            return ShimFault::noRestEquivalent($method, 'method', $row['note']);
        }
        return ShimFault::notMapped($method, 'this method (atlas: ' . $row['status'] . ' via ' . implode(', ', $row['ops']) . '; ' . $row['note'] . ')');
    }
}
