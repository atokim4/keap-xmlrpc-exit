<?php

declare(strict_types=1);

namespace KeapExit\Tests\Money;

use KeapExit\Money\MoneyKind;
use KeapExit\Money\MoneyNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyNormalizerTest extends TestCase
{
    private MoneyNormalizer $money;

    protected function setUp(): void
    {
        $this->money = new MoneyNormalizer();
    }

    public function testSpecMapKnowsTheProductPriceTrap(): void
    {
        // Write side is int64 minor units, read side is a CurrencyValue object.
        self::assertSame(MoneyKind::MinorUnits, $this->money->kindOf('CreateProductRequest_Detail', 'price'));
        self::assertSame(MoneyKind::CurrencyValue, $this->money->kindOf('RestV2Product_Detail', 'price'));
        self::assertSame(MoneyKind::Decimal, $this->money->kindOf('CreateSubscriptionPlanRequest', 'plan_price'));
        self::assertSame(MoneyKind::CurrencyValue, $this->money->kindOf('OrderV2', 'total'));
        self::assertNull($this->money->kindOf('OrderV2', 'title'));
    }

    /**
     * @return iterable<string, array{float|int|string, string, int}>
     */
    public static function minorCases(): iterable
    {
        yield '19.99 USD' => [19.99, 'USD', 1999];
        yield '0.29 USD (classic float trap)' => [0.29, 'USD', 29];
        yield '1.005 has too many decimals is rejected elsewhere; 1.1 ok' => [1.1, 'USD', 110];
        yield 'string input' => ['250.50', 'USD', 25050];
        yield 'int input' => [7, 'EUR', 700];
        yield 'JPY has no minor unit' => [1500, 'JPY', 1500];
        yield 'KWD has 3' => ['1.234', 'KWD', 1234];
        yield 'negative refund' => [-12.5, 'USD', -1250];
        yield 'large amount' => ['123456789.01', 'USD', 12345678901];
    }

    #[DataProvider('minorCases')]
    public function testFromMajorToMinorUnitsIsExact(float|int|string $major, string $currency, int $minor): void
    {
        self::assertSame($minor, $this->money->fromMajor($major, MoneyKind::MinorUnits, $currency));
    }

    public function testEveryCentValueRoundTripsExactly(): void
    {
        for ($cents = 0; $cents <= 10_000; $cents++) {
            $major = $cents / 100.0;
            $minor = $this->money->fromMajor($major, MoneyKind::MinorUnits, 'USD');
            self::assertSame($cents, $minor, (string) $major);
            self::assertSame($major, $this->money->toMajor($minor, MoneyKind::MinorUnits, 'USD'));
        }
    }

    public function testTooManyDecimalsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->money->fromMajor('19.999', MoneyKind::MinorUnits, 'USD');
    }

    public function testJpyFractionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->money->fromMajor(10.5, MoneyKind::MinorUnits, 'JPY');
    }

    public function testCurrencyValueReadUsesItsOwnCurrency(): void
    {
        self::assertSame(100.0, $this->money->toMajor(['amount' => 10000, 'currency_code' => 'USD', 'formatted_amount' => '$100.00'], MoneyKind::CurrencyValue));
        self::assertSame(10000.0, $this->money->toMajor(['amount' => 10000, 'currency_code' => 'JPY'], MoneyKind::CurrencyValue));
        self::assertSame(0.01, $this->money->toMajor(['amount' => 1], MoneyKind::CurrencyValue));
    }

    public function testCurrencyValueWrite(): void
    {
        self::assertSame(['amount' => 4999, 'currency_code' => 'EUR'], $this->money->fromMajor(49.99, MoneyKind::CurrencyValue, 'eur'));
    }

    public function testMalformedCurrencyValueRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->money->toMajor(19.99, MoneyKind::CurrencyValue);
    }

    public function testDecimalAndStringKinds(): void
    {
        self::assertSame(19.99, $this->money->toMajor(19.99, MoneyKind::Decimal));
        self::assertSame(19.99, $this->money->toMajor('19.99', MoneyKind::DecimalString));
        self::assertSame('19.99', $this->money->fromMajor(19.99, MoneyKind::DecimalString));
        self::assertSame('0.1', $this->money->fromMajor(0.1, MoneyKind::DecimalString));
        self::assertSame(5.0, $this->money->fromMajor(5, MoneyKind::Decimal));
        self::assertNull($this->money->toMajor(null, MoneyKind::Decimal));
    }

    public function testMinorUnitsRejectsFractions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->money->toMajor(19.5, MoneyKind::MinorUnits);
    }

    public function testGarbageRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->money->fromMajor('$19.99', MoneyKind::Decimal);
    }

    public function testBadCurrencyCodeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MoneyNormalizer::exponent('dollars');
    }

    public function testNonFiniteRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->money->fromMajor(INF, MoneyKind::Decimal);
    }
}
