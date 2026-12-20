<?php

declare(strict_types=1);

namespace KeapExit\Shim;

/**
 * Conversions between XML-RPC values (ints, floats, dateTime.iso8601, 0/1 flags)
 * and REST v2 JSON values (string ids, ISO-8601 strings, booleans).
 */
final class Value
{
    public static function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }
        return null;
    }

    /** XML-RPC id parameter -> REST path segment / filter value. */
    public static function restId(mixed $value, string $what): string
    {
        $id = self::id($value);
        if ($id === null || $id < 1) {
            throw ShimFault::invalidParameter('Expected a positive integer ' . $what . ', got ' . get_debug_type($value));
        }
        return (string) $id;
    }

    public static function date(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        $utc = new \DateTimeZone('UTC');
        // XML-RPC's compact form 20261220T09:30:00 and plain dates come first, then anything ISO-8601.
        foreach (['Ymd\TH:i:s', 'Y-m-d H:i:s', '!Y-m-d'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value, $utc);
            if ($parsed !== false) {
                return $parsed;
            }
        }
        try {
            return (new \DateTimeImmutable($value, $utc))->setTimezone($utc);
        } catch (\Exception) {
            return null;
        }
    }

    /** Legacy date input -> REST date-only string (birth_date, anniversary_date). */
    public static function dateOnly(mixed $value, string $field): string
    {
        $date = self::date($value);
        if ($date === null) {
            throw ShimFault::invalidParameter($field . ' is not a date: ' . (is_scalar($value) ? (string) $value : get_debug_type($value)));
        }
        return $date->format('Y-m-d');
    }

    /** Legacy 0/1 (or bool, "1", "true") -> JSON boolean. */
    public static function flag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'y'], true);
    }

    public static function string(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value)) {
            $s = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
            return $s === '-0' ? '0' : $s;
        }
        return is_scalar($value) ? (string) $value : '';
    }

    public static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
