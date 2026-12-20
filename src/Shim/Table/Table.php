<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

/**
 * One XML-RPC table (DataService name) served from REST v2. Rows are legacy-shaped:
 * legacy field names, int ids, \DateTimeImmutable dates, float money, 0/1 flags.
 */
interface Table
{
    public function name(): string;

    /**
     * Every legacy field name of the table (resources/xmlrpc-tables.json).
     *
     * @return list<string>
     */
    public function fields(): array;

    /**
     * Legacy fields this table cannot read or write over REST v2 (field => why). Asking for one is a
     * NoRestEquivalent fault, never a silently missing value.
     *
     * @return array<string, string>
     */
    public function unmapped(): array;

    /**
     * @return array<string, mixed>|null
     */
    public function load(int $id): ?array;

    /**
     * Candidate rows for a query: a superset of the matches (REST filters narrow, LegacyQuery decides).
     *
     * @param array<string, mixed> $queryData
     * @return iterable<array<string, mixed>>
     */
    public function scan(array $queryData): iterable;

    /**
     * True when scan() yields rows in ascending Id order (keyset listings: contacts, orders), which
     * lets an Id-ordered query stop reading once it has the requested page.
     */
    public function scanIsIdOrdered(): bool;

    /**
     * @param array<string, mixed> $values
     */
    public function create(array $values): int;

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): int;

    public function delete(int $id): bool;
}
