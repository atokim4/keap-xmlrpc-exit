<?php

declare(strict_types=1);

namespace KeapExit\Money;

/**
 * Converts between XML-RPC money (a double in major units, e.g. ProductPrice 19.99)
 * and the four representations REST v2 uses (see resources/money-fields.json).
 *
 * All scaling is done on decimal strings, so 19.99 never becomes 1998 minor units.
 */
final class MoneyNormalizer
{
    /** ISO 4217 currencies whose minor unit is not 2 digits. */
    private const EXPONENTS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0,
        'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    /** @var array<string, MoneyKind> */
    private array $fields = [];

    public function __construct(?string $file = null, private readonly string $defaultCurrency = 'USD')
    {
        $file ??= dirname(__DIR__, 2) . '/resources/money-fields.json';
        $raw = file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || !is_array($data['fields'] ?? null)) {
            throw new \RuntimeException('Cannot read money field map ' . $file);
        }
        foreach ($data['fields'] as $field => $kind) {
            if (is_string($field) && is_string($kind)) {
                $this->fields[$field] = MoneyKind::from($kind);
            }
        }
    }

    public function kindOf(string $schema, string $property): ?MoneyKind
    {
        return $this->fields[$schema . '.' . $property] ?? null;
    }

    /**
     * REST value -> XML-RPC style major-unit float (null stays null).
     */
    public function toMajor(mixed $value, MoneyKind $kind, ?string $currency = null): ?float
    {
        if ($value === null) {
            return null;
        }
        return match ($kind) {
            MoneyKind::Decimal => self::number($value),
            MoneyKind::DecimalString => (float) self::decimalString($value),
            MoneyKind::MinorUnits => (float) self::shift((string) self::integer($value), -self::exponent($currency ?? $this->defaultCurrency)),
            MoneyKind::CurrencyValue => $this->currencyValueToMajor($value, $currency),
        };
    }

    /**
     * XML-RPC major-unit amount -> value to send in a REST v2 request body.
     *
     * @return float|int|string|array{amount: int, currency_code: string}
     */
    public function fromMajor(float|int|string $major, MoneyKind $kind, ?string $currency = null): float|int|string|array
    {
        $currency = strtoupper($currency ?? $this->defaultCurrency);
        $decimal = self::decimalString($major);
        return match ($kind) {
            MoneyKind::Decimal => (float) $decimal,
            MoneyKind::DecimalString => $decimal,
            MoneyKind::MinorUnits => self::toMinor($decimal, $currency),
            MoneyKind::CurrencyValue => ['amount' => self::toMinor($decimal, $currency), 'currency_code' => $currency],
        };
    }

    public static function exponent(string $currency): int
    {
        $currency = strtoupper($currency);
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('Not an ISO 4217 code: ' . $currency);
        }
        return self::EXPONENTS[$currency] ?? 2;
    }

    private function currencyValueToMajor(mixed $value, ?string $currency): float
    {
        if (!is_array($value) || !array_key_exists('amount', $value)) {
            throw new \UnexpectedValueException('Expected a CurrencyValue object {amount, currency_code}');
        }
        $code = is_string($value['currency_code'] ?? null) && $value['currency_code'] !== '' ? $value['currency_code'] : ($currency ?? $this->defaultCurrency);
        return (float) self::shift((string) self::integer($value['amount']), -self::exponent($code));
    }

    private static function toMinor(string $decimal, string $currency): int
    {
        $exp = self::exponent($currency);
        $frac = explode(".", ltrim($decimal, "-"))[1] ?? "";
        if (strlen(rtrim($frac, '0')) > $exp) {
            throw new \InvalidArgumentException(sprintf('%s has more decimals than %s allows (%d)', $decimal, $currency, $exp));
        }
        return (int) self::shift($decimal, $exp);
    }

    /**
     * Multiply a decimal string by 10^$places (negative = divide), exactly.
     */
    private static function shift(string $decimal, int $places): string
    {
        $negative = str_starts_with($decimal, '-');
        [$int, $frac] = array_pad(explode('.', ltrim($decimal, '-+')), 2, '');
        $digits = $int . $frac;
        $point = strlen($int) + $places;
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point) . $digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }
        $whole = ltrim(substr($digits, 0, $point), '0');
        $rest = rtrim(substr($digits, $point), '0');
        $out = ($whole === '' ? '0' : $whole) . ($rest === '' ? '' : '.' . $rest);
        return ($negative && $out !== '0') ? '-' . $out : $out;
    }

    private static function decimalString(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('Money must be finite');
            }
            // shortest repr that round-trips: 19.99 stays "19.99", not "19.989999999999998"
            $repr = rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');
            $short = (string) $value;
            return (preg_match('/^-?\d+(\.\d+)?$/', $short) === 1) ? $short : $repr;
        }
        if (is_string($value) && preg_match('/^\s*-?\d+(\.\d+)?\s*$/', $value) === 1) {
            return trim($value);
        }
        throw new \InvalidArgumentException('Not a money amount: ' . var_export($value, true));
    }

    private static function number(mixed $value): float
    {
        return (float) self::decimalString($value);
    }

    private static function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        throw new \InvalidArgumentException('Expected integer minor units, got ' . var_export($value, true));
    }
}
