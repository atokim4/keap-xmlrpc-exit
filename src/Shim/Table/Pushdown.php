<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\LegacyQuery;
use KeapExit\Shim\Value;

/**
 * Turns one XML-RPC query condition into a REST v2 `filter` clause when that is safe, i.e. the REST
 * clause can only return a SUPERSET of the legacy matches. Anything else returns null and is
 * evaluated client-side by LegacyQuery. Values containing ',' or ';' are never pushed down: ','
 * means "set" and ';' separates clauses in the REST filter grammar (the Dec 2026 forum report about
 * tag names with ',' is the same grammar biting).
 */
final class Pushdown
{
    /**
     * @param bool $prefix  the REST field documents trailing-* prefix matching
     * @param bool $ordered the REST field documents > >= < <= (ids)
     */
    public static function clause(string $restField, mixed $wanted, bool $prefix = false, bool $ordered = false): ?string
    {
        if (is_array($wanted) || is_bool($wanted) || $wanted instanceof \DateTimeInterface || $wanted === null) {
            return null;
        }
        $value = Value::string($wanted);
        if ($value === '' || str_contains($value, ',') || str_contains($value, ';')) {
            return null;
        }
        $comparison = LegacyQuery::comparison($value);
        if ($comparison !== null) {
            [$op, $operand] = $comparison;
            if ($ordered && $op !== '<>' && preg_match('/^\d+$/', $operand) === 1) {
                return $restField . $op . $operand;
            }
            return null;
        }
        if (str_starts_with($value, '~')) {
            return null; // ~null~ and friends
        }
        if (str_contains($value, '%')) {
            $stem = rtrim($value, '%');
            if (!$prefix || $stem === '' || str_contains($stem, '%') || str_contains($stem, '*')) {
                return null;
            }
            return $restField . '==' . $stem . '*';
        }
        if (str_contains($value, '*')) {
            return null; // a literal '*' would turn into a REST wildcard
        }
        return $restField . '==' . $value;
    }

    /**
     * @param list<string|null> $clauses
     */
    public static function join(array $clauses): ?string
    {
        $clauses = array_values(array_filter($clauses, static fn (?string $c): bool => $c !== null));
        return $clauses === [] ? null : implode(';', $clauses);
    }
}
