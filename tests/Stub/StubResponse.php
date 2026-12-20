<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

final class StubResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function json(int $status, mixed $payload, array $headers = []): self
    {
        return new self($status, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), ['Content-Type' => 'application/json'] + $headers);
    }

    public static function error(int $status, string $message, string $statusText = 'INVALID_ARGUMENT', array $headers = []): self
    {
        return self::json($status, ['code' => $status, 'message' => $message, 'status' => $statusText], $headers);
    }
}
