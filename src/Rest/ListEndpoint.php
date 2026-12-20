<?php

declare(strict_types=1);

namespace KeapExit\Rest;

/**
 * One paginated REST v2 list operation, as described by resources/pagination.json.
 */
final class ListEndpoint
{
    /**
     * @param list<string> $orderBy
     * @param list<string> $timeFilters
     */
    public function __construct(
        public readonly string $operationId,
        public readonly string $path,
        public readonly string $itemsKey,
        public readonly string $strategy,
        public readonly array $orderBy = [],
        public readonly array $timeFilters = [],
        public readonly int $maxPageSize = 1000,
        public readonly string $keysetField = 'id',
    ) {
        if (!in_array($strategy, ['id_keyset', 'time_window', 'none'], true)) {
            throw new \InvalidArgumentException('Unknown pagination strategy ' . $strategy);
        }
        if (preg_match('/^[a-z_]+$/', $keysetField) !== 1) {
            throw new \InvalidArgumentException('Bad keyset field ' . $keysetField);
        }
    }

    public function supportsIdKeyset(): bool
    {
        return $this->strategy === 'id_keyset';
    }
}
