<?php

declare(strict_types=1);

namespace KeapExit\Tests\Spec;

use KeapExit\Spec\SchemaValidator;
use PHPUnit\Framework\TestCase;

final class SchemaValidatorTest extends TestCase
{
    private static ?SchemaValidator $validator = null;

    private static function v(): SchemaValidator
    {
        return self::$validator ??= SchemaValidator::fromFile();
    }

    /** @return array<string, mixed> */
    private static function ref(string $name): array
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    public function testValidCurrencyValue(): void
    {
        self::assertSame([], self::v()->validate(['amount' => 1999, 'currency_code' => 'USD', 'formatted_amount' => '$19.99'], self::ref('CurrencyValue')));
    }

    public function testDoubleWhereInt64ExpectedIsRejected(): void
    {
        $errors = self::v()->validate(['amount' => 19.99, 'currency_code' => 'USD'], self::ref('CurrencyValue'));
        self::assertSame(['$.amount: expected integer, got float'], $errors);
    }

    public function testListContactsResponseShape(): void
    {
        self::assertSame([], self::v()->validate(['contacts' => [['id' => '5', 'given_name' => 'Ann']], 'next_page_token' => 'x'], self::ref('ListContactsResponse')));
        $errors = self::v()->validate(['contacts' => [['id' => 5]]], self::ref('ListContactsResponse'));
        self::assertNotSame([], $errors);
        self::assertStringStartsWith('$.contacts[0].id', $errors[0]);
    }

    public function testEmptyJsonObjectDecodedAsEmptyArrayIsAnObject(): void
    {
        self::assertSame([], self::v()->validate([], ['type' => 'object']));
    }

    public function testRequiredAndAdditionalProperties(): void
    {
        $schema = ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'string']], 'additionalProperties' => false];
        self::assertSame(['$: missing required "a"', '$: unexpected property "b"'], self::v()->validate(['b' => 1], $schema));
    }

    public function testNullableAndTypeLists(): void
    {
        self::assertSame([], self::v()->validate(null, ['type' => 'string', 'nullable' => true]));
        self::assertSame([], self::v()->validate(null, ['type' => ['string', 'null']]));
        self::assertNotSame([], self::v()->validate(null, ['type' => 'string']));
    }

    public function testEnumAndFormats(): void
    {
        self::assertNotSame([], self::v()->validate('MAYBE', ['type' => 'string', 'enum' => ['YES', 'NO']]));
        self::assertSame([], self::v()->validate('2026-12-20T10:00:00.000Z', ['type' => 'string', 'format' => 'date-time']));
        self::assertNotSame([], self::v()->validate('20/12/2026', ['type' => 'string', 'format' => 'date-time']));
        self::assertNotSame([], self::v()->validate('2026-12-20T10:00', ['type' => 'string', 'format' => 'date']));
        self::assertNotSame([], self::v()->validate(3_000_000_000, ['type' => 'integer', 'format' => 'int32']));
    }

    public function testOneOfAndAllOf(): void
    {
        $oneOf = ['oneOf' => [['type' => 'string'], ['type' => 'integer']]];
        self::assertSame([], self::v()->validate(5, $oneOf));
        self::assertSame(['$: matches none of oneOf'], self::v()->validate(true, $oneOf));
        $allOf = ['allOf' => [['type' => 'object', 'required' => ['x']], ['type' => 'object', 'required' => ['y']]]];
        self::assertSame(['$: missing required "y"'], self::v()->validate(['x' => 1], $allOf));
    }

    public function testBoundsAndLengths(): void
    {
        self::assertNotSame([], self::v()->validate(1001, ['type' => 'integer', 'maximum' => 1000]));
        self::assertNotSame([], self::v()->validate('', ['type' => 'string', 'minLength' => 1]));
        self::assertNotSame([], self::v()->validate([1, 2, 3], ['type' => 'array', 'maxItems' => 2]));
    }

    public function testUnknownSchemaThrows(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        self::v()->validate([], self::ref('NoSuchSchema'));
    }
}
