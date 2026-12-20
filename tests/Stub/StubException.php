<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

/** Thrown by a handler to answer with a Keap-style error body. */
final class StubException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly string $statusText = 'INVALID_ARGUMENT')
    {
        parent::__construct($message);
    }
}
