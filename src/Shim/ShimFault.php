<?php

declare(strict_types=1);

namespace KeapExit\Shim;

/**
 * Raised where the legacy XML-RPC API would have returned a fault. The message keeps the
 * legacy "[Code]text" shape so existing `str_contains($e->getMessage(), 'RecordNotFound')`
 * checks keep working; codes that only exist in the shim are NoRestEquivalent, NotMapped
 * and QueryTooBroad.
 */
final class ShimFault extends \RuntimeException
{
    private function __construct(public readonly string $faultCode, string $message, ?\Throwable $previous = null)
    {
        parent::__construct('[' . $faultCode . ']' . $message, 0, $previous);
    }

    public static function recordNotFound(string $table, int|string $id, ?\Throwable $previous = null): self
    {
        return new self('RecordNotFound', 'Record was not found: ' . $table . ' ' . $id, $previous);
    }

    public static function noFieldFound(string $table, string $field): self
    {
        return new self('NoFieldFound', 'No field found: ' . $table . '.' . $field);
    }

    public static function invalidParameter(string $message): self
    {
        return new self('InvalidParameter', $message);
    }

    /** The field exists in XML-RPC but REST v2 has no property for it (see resources/atlas.json). */
    public static function noRestEquivalent(string $table, string $field, string $why): self
    {
        return new self('NoRestEquivalent', $table . '.' . $field . ': ' . $why);
    }

    /** REST v2 has a place for it, the shim does not translate it (yet). Never silently dropped. */
    public static function notMapped(string $table, string $what): self
    {
        return new self('NotMapped', $table . ': ' . $what . ' is not translated by this shim');
    }

    public static function queryTooBroad(string $table, int $scanned): self
    {
        return new self('QueryTooBroad', sprintf('%s: more than %d rows had to be read to answer this query client-side. Add an exact or prefix condition on a field REST v2 can filter, or raise maxScan.', $table, $scanned));
    }
}
