<?php

declare(strict_types=1);

namespace KeapExit\Atlas;

/**
 * Joins the hand-curated judgments (resources/atlas-map.json) with machine facts:
 * the XML-RPC catalog (legacy SDK file:line per method), the REST v2 operation index
 * (official swagger.yml line per operation) and the legacy table field lists.
 * Any judgment that names a missing operation, method or table is an error, so the
 * atlas cannot drift from the spec it cites.
 */
final class AtlasBuilder
{
    public const STATUSES = ['exact', 'multi-call', 'partial', 'none'];
    private const TABLE_VERBS = ['list', 'get', 'create', 'update', 'delete'];

    /** @var array<string, array{method: string, path: string, spec_line: int}> */
    private array $operations = [];

    /** @var array<string, list<string>> */
    private array $legacySources = [];

    /** @var array<string, string> */
    private array $tableSources = [];

    /**
     * @param array<string, mixed> $catalog resources/xmlrpc-catalog.json
     * @param array<string, mixed> $operations resources/rest-v2-operations.json
     * @param array<string, mixed> $tables resources/xmlrpc-tables.json
     * @param array<string, mixed> $map resources/atlas-map.json
     */
    public function __construct(array $catalog, array $operations, array $tables, private readonly array $map)
    {
        foreach (self::listOf($operations['operations'] ?? []) as $op) {
            $this->operations[self::str($op['operationId'] ?? null)] = [
                'method' => self::str($op['method'] ?? null),
                'path' => self::str($op['path'] ?? null),
                'spec_line' => is_int($op['spec_line'] ?? null) ? $op['spec_line'] : 0,
            ];
        }
        foreach (self::listOf($catalog['methods'] ?? []) as $method) {
            $sources = [];
            foreach (self::listOf($method['aliases'] ?? []) as $alias) {
                $sources[] = self::str($alias['source'] ?? null);
            }
            $this->legacySources[self::str($method['method'] ?? null)] = $sources;
        }
        $tableRows = is_array($tables['tables'] ?? null) ? $tables['tables'] : [];
        foreach ($tableRows as $name => $row) {
            $this->tableSources[(string) $name] = is_array($row) ? self::str($row['source'] ?? null) : '';
        }
    }

    public static function fromResources(?string $dir = null): self
    {
        $dir ??= dirname(__DIR__, 2) . '/resources';
        return new self(self::load($dir . '/xmlrpc-catalog.json'), self::load($dir . '/rest-v2-operations.json'), self::load($dir . '/xmlrpc-tables.json'), self::load($dir . '/atlas-map.json'));
    }

    /**
     * @return array{methods: list<array<string, mixed>>, tables: list<array<string, mixed>>, summary: array<string, int>, errors: list<string>}
     */
    public function build(): array
    {
        $errors = [];
        $judged = is_array($this->map['methods'] ?? null) ? $this->map['methods'] : [];
        $methods = [];
        $summary = array_fill_keys(self::STATUSES, 0);
        foreach ($this->legacySources as $method => $sources) {
            $row = $judged[$method] ?? null;
            if (!is_array($row)) {
                $errors[] = 'no judgment for catalog method ' . $method;
                continue;
            }
            $status = self::str($row['status'] ?? null);
            if (!in_array($status, self::STATUSES, true)) {
                $errors[] = $method . ': bad status ' . $status;
                continue;
            }
            $ops = [];
            foreach (self::listOf($row['ops'] ?? [], true) as $operationId) {
                $ops[] = $this->operation(self::str($operationId), $method, $errors);
            }
            if ($status !== 'none' && $ops === [] && !str_starts_with($method, 'DataService.')) {
                $errors[] = $method . ': status ' . $status . ' needs at least one operation';
            }
            if ($status === 'none' && $ops !== []) {
                $errors[] = $method . ': status none must not list operations';
            }
            $summary[$status]++;
            $methods[] = ['method' => $method, 'status' => $status, 'rest' => $ops, 'note' => self::str($row['note'] ?? ''), 'legacy_sources' => $sources];
        }
        foreach (array_keys($judged) as $method) {
            if (!isset($this->legacySources[(string) $method])) {
                $errors[] = 'judgment for unknown method ' . $method;
            }
        }

        $tables = [];
        $tableJudgments = is_array($this->map['tables'] ?? null) ? $this->map['tables'] : [];
        foreach ($tableJudgments as $table => $row) {
            $table = (string) $table;
            if (!is_array($row)) {
                continue;
            }
            if (!isset($this->tableSources[$table])) {
                $errors[] = 'unknown legacy table ' . $table;
            }
            $status = self::str($row['status'] ?? null);
            if (!in_array($status, self::STATUSES, true)) {
                $errors[] = 'table ' . $table . ': bad status ' . $status;
            }
            $verbs = [];
            foreach (self::TABLE_VERBS as $verb) {
                if (isset($row[$verb])) {
                    $verbs[$verb] = $this->operation(self::str($row[$verb]), 'table ' . $table, $errors);
                }
            }
            $tables[] = ['table' => $table, 'status' => $status, 'rest' => $verbs, 'note' => self::str($row['note'] ?? ''), 'legacy_source' => $this->tableSources[$table] ?? ''];
        }
        return ['methods' => $methods, 'tables' => $tables, 'summary' => $summary, 'errors' => $errors];
    }

    /**
     * What scripts/build-atlas.php publishes: the built atlas plus the parity verdicts from
     * resources/parity.json (when present) and their count in the summary.
     *
     * @param array<mixed>|null $parity decoded resources/parity.json
     * @return array{methods: list<array<string, mixed>>, tables: list<array<string, mixed>>, summary: array<string, int>, errors: list<string>}
     */
    public function buildPublished(?array $parity): array
    {
        $atlas = $this->build();
        if ($parity !== null) {
            $atlas['methods'] = self::withParity($atlas['methods'], $parity);
            $atlas['summary']['verified_by_parity'] = count(array_filter($atlas['methods'], static fn (array $m): bool => ($m['verified'] ?? '') === 'parity'));
        }
        return $atlas;
    }

    /**
     * Marks each method with how far it is proven: "parity" when every parity scenario that
     * exercises it passed (resources/parity.json), else "spec-read" (a judgment against the spec).
     *
     * @param list<array<string, mixed>> $methods
     * @param array<mixed> $parity decoded resources/parity.json
     * @return list<array<string, mixed>>
     */
    public static function withParity(array $methods, array $parity): array
    {
        $byMethod = is_array($parity['methods'] ?? null) ? $parity['methods'] : [];
        foreach ($methods as $i => $row) {
            $stats = $byMethod[self::str($row['method'] ?? null)] ?? null;
            $total = is_array($stats) && is_int($stats['scenarios'] ?? null) ? $stats['scenarios'] : 0;
            $passed = is_array($stats) && is_int($stats['parity'] ?? null) ? $stats['parity'] : 0;
            $methods[$i]['verified'] = $total > 0 && $passed === $total ? 'parity' : 'spec-read';
            $methods[$i]['parity_scenarios'] = $total;
        }
        return $methods;
    }

    /**
     * @param list<array<string, mixed>> $methods
     */
    public static function toCsv(array $methods): string
    {
        $out = fopen('php://temp', 'w+');
        if ($out === false) {
            throw new \RuntimeException('temp stream');
        }
        fputcsv($out, ['xmlrpc_method', 'status', 'rest_v2', 'spec_lines', 'note', 'legacy_sources', 'verified'], ',', '"', '');
        foreach ($methods as $row) {
            $rest = [];
            $lines = [];
            foreach (self::listOf($row['rest'] ?? []) as $op) {
                $rest[] = self::str($op['operationId'] ?? null) . ' ' . self::str($op['method'] ?? null) . ' ' . self::str($op['path'] ?? null);
                $lines[] = 'swagger.yml:' . (is_int($op['spec_line'] ?? null) ? $op['spec_line'] : 0);
            }
            $sources = array_map(static fn (mixed $s): string => self::str($s), self::listOf($row['legacy_sources'] ?? [], true));
            fputcsv($out, [self::str($row['method'] ?? null), self::str($row['status'] ?? null), implode(' | ', $rest), implode(' | ', $lines), self::str($row['note'] ?? null), implode(' | ', $sources), self::str($row['verified'] ?? 'spec-read')], ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /**
     * @param list<string> $errors
     * @return array{operationId: string, method: string, path: string, spec_line: int}
     */
    private function operation(string $operationId, string $context, array &$errors): array
    {
        $op = $this->operations[$operationId] ?? null;
        if ($op === null) {
            $errors[] = $context . ': operationId ' . $operationId . ' is not in the official spec';
            return ['operationId' => $operationId, 'method' => '?', 'path' => '?', 'spec_line' => 0];
        }
        return ['operationId' => $operationId] + $op;
    }

    /**
     * @return array<string, mixed>
     */
    private static function load(string $file): array
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read ' . $file);
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('Malformed ' . $file);
        }
        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return ($scalars is true ? list<mixed> : list<array<string, mixed>>)
     */
    private static function listOf(mixed $value, bool $scalars = false): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if ($scalars || is_array($item)) {
                $out[] = $item;
            }
        }
        /** @var list<array<string, mixed>> $out */
        return $out;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
