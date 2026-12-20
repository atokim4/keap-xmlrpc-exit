<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilterExpressionTest extends TestCase
{
    /**
     * @return array<string, \Closure(array<string, mixed>): mixed>
     */
    private static function accessors(): array
    {
        return [
            'id' => static fn (array $r): string => (string) $r['id'],
            'ids' => static fn (array $r): string => (string) $r['id'],
            'name' => static fn (array $r): ?string => $r['name'] ?? null,
            'email' => static fn (array $r): array => $r['emails'] ?? [],
            'paid' => static fn (array $r): bool => $r['paid'] ?? false,
        ];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function cases(): iterable
    {
        yield 'equality is case-insensitive' => ['name==mary', true];
        yield 'prefix wildcard' => ['name==Ma*', true];
        yield 'wildcard is prefix only' => ['name==ary*', false];
        yield 'numeric greater' => ['id>9', true];
        yield 'numeric compare is not lexical' => ['id<9', false];
        yield 'not equal' => ['id!=10', false];
        yield 'set membership' => ['ids==1,10,4', true];
        yield 'set miss' => ['ids==1,2', false];
        yield 'any element of a set-valued field' => ['email==second@example.com', true];
        yield 'boolean' => ['paid==true', true];
        yield 'clauses are ANDed' => ['name==Mary;id>=11', false];
        yield 'empty clauses ignored' => ['name==Mary;;', true];
    }

    #[DataProvider('cases')]
    public function testMatching(string $filter, bool $expected): void
    {
        $row = ['id' => '10', 'name' => 'Mary', 'emails' => ['first@example.com', 'second@example.com'], 'paid' => true];
        $expr = new FilterExpression($filter, array_keys(self::accessors()));
        self::assertSame($expected, $expr->matches($row, self::accessors()));
    }

    public function testUndocumentedFieldIsRejected(): void
    {
        $this->expectException(StubException::class);
        $this->expectExceptionMessage('Invalid filter field "shoe"');
        new FilterExpression('shoe==42', ['name']);
    }

    public function testMalformedClauseIsRejected(): void
    {
        $this->expectException(StubException::class);
        new FilterExpression('name~Mary', ['name']);
    }

    public function testValueLookup(): void
    {
        $expr = new FilterExpression('name==Mary;id>3', ['name', 'id']);
        self::assertSame('Mary', $expr->value('name'));
        self::assertNull($expr->value('email'));
    }
}
