<?php

declare(strict_types=1);

namespace KeapExit\Http;

/**
 * Decides whether and how long to wait before retrying a REST v2 call.
 *
 * Retry-After is honoured in both RFC 9110 forms (delta-seconds and HTTP-date).
 * "Retry-After: 0" means "retry now" and is NOT treated as a missing header.
 */
final class RetryPolicy
{
    /** @var list<int> */
    private const RETRYABLE = [429, 502, 503, 504];

    public function __construct(
        public readonly int $maxAttempts = 5,
        private readonly float $baseDelaySeconds = 1.0,
        private readonly float $maxDelaySeconds = 60.0,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be >= 1');
        }
    }

    public function shouldRetry(Response $response, int $attempt, string $method): bool
    {
        if ($attempt >= $this->maxAttempts || !in_array($response->status, self::RETRYABLE, true)) {
            return false;
        }
        // A 5xx on a non-idempotent call may already have been applied; only 429 is a guaranteed no-op.
        return $response->status === 429 || in_array($method, ['GET', 'PUT', 'DELETE', 'HEAD'], true);
    }

    /**
     * Seconds to wait before attempt number $attempt + 1.
     */
    public function delaySeconds(Response $response, int $attempt, ?int $now = null): float
    {
        $retryAfter = $response->header('Retry-After');
        if ($retryAfter !== null) {
            $parsed = self::parseRetryAfter($retryAfter, $now ?? time());
            if ($parsed !== null) {
                return min($parsed, $this->maxDelaySeconds);
            }
        }
        return min($this->baseDelaySeconds * (2 ** ($attempt - 1)), $this->maxDelaySeconds);
    }

    public static function parseRetryAfter(string $value, int $now): ?float
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $value) === 1) {
            return (float) $value;
        }
        $timestamp = strtotime($value);
        if ($timestamp === false || preg_match('/\d{4}/', $value) !== 1) {
            return null;
        }
        return (float) max(0, $timestamp - $now);
    }
}
