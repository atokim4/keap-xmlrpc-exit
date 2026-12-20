<?php

declare(strict_types=1);

namespace KeapExit\Rest;

/**
 * Loads resources/pagination.json (generated from Keap's official swagger.yml).
 */
final class EndpointCatalog
{
    /** @var array<string, ListEndpoint> */
    private array $byOperation = [];

    public function __construct(?string $file = null)
    {
        $file ??= dirname(__DIR__, 2) . '/resources/pagination.json';
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read ' . $file);
        }
        $rows = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($rows)) {
            throw new \RuntimeException('Malformed ' . $file);
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['operationId'] ?? null) || !is_string($row['path'] ?? null)
                || !is_string($row['items_key'] ?? null) || !is_string($row['strategy'] ?? null)) {
                throw new \RuntimeException('Malformed row in ' . $file);
            }
            $this->byOperation[$row['operationId']] = new ListEndpoint(
                $row['operationId'],
                $row['path'],
                $row['items_key'],
                $row['strategy'],
                self::strings($row['order_by'] ?? []),
                self::strings($row['time_filters'] ?? []),
                is_int($row['max_page_size'] ?? null) ? $row['max_page_size'] : 1000,
                is_string($row['keyset_field'] ?? null) ? $row['keyset_field'] : 'id',
            );
        }
    }

    public function get(string $operationId): ListEndpoint
    {
        return $this->byOperation[$operationId] ?? throw new \OutOfBoundsException('Unknown list operation ' . $operationId);
    }

    /**
     * @return array<string, ListEndpoint>
     */
    public function all(): array
    {
        return $this->byOperation;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
