<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

/**
 * Keap REST v2 `filter` grammar as documented in the spec: clauses joined by ';',
 * operators == != > >= < <=, trailing '*' = case-insensitive prefix match, ',' = set.
 * Fields not documented for the operation are rejected (400), like an unknown column.
 */
final class FilterExpression
{
    /** @var list<array{field: string, op: string, value: string}> */
    public readonly array $clauses;

    /**
     * @param list<string> $allowed
     */
    public function __construct(string $filter, array $allowed)
    {
        $clauses = [];
        foreach (explode(';', $filter) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^([A-Za-z0-9_]+)(==|!=|>=|<=|>|<)(.*)$/s', $part, $m) !== 1) {
                throw new StubException(400, 'Malformed filter clause "' . $part . '"');
            }
            if (!in_array($m[1], $allowed, true)) {
                throw new StubException(400, 'Invalid filter field "' . $m[1] . '"');
            }
            $clauses[] = ['field' => $m[1], 'op' => $m[2], 'value' => $m[3]];
        }
        $this->clauses = $clauses;
    }

    public function value(string $field): ?string
    {
        foreach ($this->clauses as $clause) {
            if ($clause['field'] === $field) {
                return $clause['value'];
            }
        }
        return null;
    }

    /**
     * @param array<string, \Closure(array<string, mixed>): (string|int|float|bool|list<string>|null)> $accessors
     * @param array<string, mixed> $row
     */
    public function matches(array $row, array $accessors): bool
    {
        foreach ($this->clauses as $clause) {
            $accessor = $accessors[$clause['field']] ?? null;
            if ($accessor === null) {
                throw new StubException(400, 'Filter field "' . $clause['field'] . '" is not supported by this stub');
            }
            if (!self::test($accessor($row), $clause['op'], $clause['value'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string|int|float|bool|list<string>|null $actual
     */
    private static function test(string|int|float|bool|array|null $actual, string $op, string $expected): bool
    {
        if (is_array($actual)) {
            // set-valued field (e.g. all email addresses of a contact): any element may match
            foreach ($actual as $item) {
                if (self::test($item, $op, $expected)) {
                    return true;
                }
            }
            return false;
        }
        if ($actual === null) {
            return $op === '!=' ;
        }
        if (is_bool($actual)) {
            $actual = $actual ? 'true' : 'false';
        }
        $actual = (string) $actual;
        if ($op === '==' && str_contains($expected, ',')) {
            return in_array($actual, array_map('trim', explode(',', $expected)), true);
        }
        if ($op === '==' && str_ends_with($expected, '*')) {
            return str_starts_with(mb_strtolower($actual), mb_strtolower(substr($expected, 0, -1)));
        }
        if (is_numeric($actual) && is_numeric($expected)) {
            $cmp = (float) $actual <=> (float) $expected;
        } else {
            $cmp = strcmp($actual, $expected);
        }
        return match ($op) {
            '==' => $op === '==' && (is_numeric($actual) && is_numeric($expected) ? $cmp === 0 : strcasecmp($actual, $expected) === 0),
            '!=' => $cmp !== 0,
            '>' => $cmp > 0,
            '>=' => $cmp >= 0,
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            default => false,
        };
    }
}
