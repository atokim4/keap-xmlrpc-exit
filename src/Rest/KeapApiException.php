<?php

declare(strict_types=1);

namespace KeapExit\Rest;

final class KeapApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $method,
        public readonly string $path,
        public readonly string $responseBody,
    ) {
        parent::__construct(sprintf('Keap REST %s %s failed with HTTP %d: %s', $method, $path, $status, self::summary($responseBody)), $status);
    }

    private static function summary(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])) {
            return $decoded['message'];
        }
        return mb_substr(trim($body), 0, 200);
    }
}
