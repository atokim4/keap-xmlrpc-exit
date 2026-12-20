<?php

declare(strict_types=1);

namespace KeapExit\Shim;

/**
 * DataService.query semantics, evaluated client-side on legacy-shaped rows:
 * '%' wildcard anywhere (case-insensitive), '~null~' = empty, '~<~' '~<=~' '~>~' '~>=~' '~<>~'
 * comparisons (numeric when both sides are numbers), every other value = case-insensitive equality.
 * Ordering: by one field ascending with Id as tie-breaker; descending is the exact reverse.
 *
 * REST v2 filters are only used to narrow what is fetched (see Table\Pushdown); the final answer
 * is always decided here, so a pushed-down filter that is looser than XML-RPC cannot leak rows.
 */
final class LegacyQuery
{
    public const MAX_LIMIT = 1000;

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $queryData
     */
    public static function matches(array $row, array $queryData): bool
    {
        foreach ($queryData as $field => $wanted) {
            if (!self::fieldMatches($row[$field] ?? null, $wanted)) {
                return false;
            }
        }
        return true;
    }

    public static function fieldMatches(mixed $actualValue, mixed $wantedValue): bool
    {
        $actual = Value::string($actualValue);
        $wanted = Value::string($wantedValue);
        if ($wanted === '~null~') {
            return $actual === '';
        }
        $comparison = self::comparison($wanted);
        if ($comparison !== null) {
            [$op, $operand] = $comparison;
            if ($actual === '' && $op !== '<>') {
                return false;
            }
            $cmp = is_numeric($actual) && is_numeric($operand) ? (float) $actual <=> (float) $operand : strcmp($actual, $operand);
            return match ($op) {
                '<>' => $cmp !== 0,
                '<=' => $cmp <= 0,
                '>=' => $cmp >= 0,
                '<' => $cmp < 0,
                default => $cmp > 0,
            };
        }
        if (is_numeric($actual) && is_numeric($wanted) && !str_contains($wanted, '%')) {
            return (float) $actual === (float) $wanted;
        }
        $pattern = '/^' . str_replace('%', '.*', preg_quote($wanted, '/')) . '$/isu';
        return preg_match($pattern, $actual) === 1;
    }

    /**
     * @return array{string, string}|null [operator, operand] for '~>=~ 5' style values
     */
    public static function comparison(string $wanted): ?array
    {
        if (preg_match('/^~(<>|<=|>=|<|>)~\s*(.*)$/s', $wanted, $m) !== 1) {
            return null;
        }
        return [$m[1], $m[2]];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function sort(array $rows, string $orderBy, bool $ascending): array
    {
        usort($rows, static function (array $a, array $b) use ($orderBy): int {
            $x = Value::string($a[$orderBy] ?? null);
            $y = Value::string($b[$orderBy] ?? null);
            $c = is_numeric($x) && is_numeric($y) ? (float) $x <=> (float) $y : strcmp($x, $y);
            return $c !== 0 ? $c : ((int) Value::id($a['Id'] ?? 0) <=> (int) Value::id($b['Id'] ?? 0));
        });
        return $ascending ? $rows : array_reverse($rows);
    }

    public static function checkPaging(int $limit, int $page): void
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw ShimFault::invalidParameter('Limit must be between 1 and ' . self::MAX_LIMIT);
        }
        if ($page < 0) {
            throw ShimFault::invalidParameter('Page must be >= 0');
        }
    }

    /**
     * Legacy structs omit empty fields; only the requested fields are returned.
     *
     * @param array<string, mixed> $row
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    public static function project(array $row, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            if (!Value::isEmpty($value)) {
                $out[$field] = $value;
            }
        }
        return $out;
    }
}
