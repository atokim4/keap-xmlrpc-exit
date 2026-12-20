<?php

declare(strict_types=1);

namespace KeapExit\Tests\Http;

use KeapExit\Http\Response;
use KeapExit\Http\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testRetryAfterZeroMeansRetryNowNotMissing(): void
    {
        $policy = new RetryPolicy(baseDelaySeconds: 8.0);
        $response = new Response(429, ['Retry-After' => '0']);
        self::assertSame(0.0, $policy->delaySeconds($response, 1));
    }

    public function testDeltaSecondsHonoured(): void
    {
        self::assertSame(7.0, (new RetryPolicy())->delaySeconds(new Response(429, ['retry-after' => '7']), 1));
    }

    public function testHttpDateHonoured(): void
    {
        $now = 1_800_000_000;
        $date = gmdate('D, d M Y H:i:s \G\M\T', $now + 12);
        self::assertSame(12.0, (new RetryPolicy())->delaySeconds(new Response(429, ['Retry-After' => $date]), 1, $now));
    }

    public function testHttpDateInThePastIsZero(): void
    {
        $now = 1_800_000_000;
        $date = gmdate('D, d M Y H:i:s \G\M\T', $now - 30);
        self::assertSame(0.0, RetryPolicy::parseRetryAfter($date, $now));
    }

    public function testGarbageRetryAfterFallsBackToExponential(): void
    {
        $policy = new RetryPolicy(baseDelaySeconds: 1.0);
        self::assertSame(4.0, $policy->delaySeconds(new Response(429, ['Retry-After' => 'soon']), 3));
    }

    public function testDelayIsCapped(): void
    {
        $policy = new RetryPolicy(maxDelaySeconds: 30.0);
        self::assertSame(30.0, $policy->delaySeconds(new Response(429, ['Retry-After' => '3600']), 1));
        self::assertSame(30.0, $policy->delaySeconds(new Response(503), 20));
    }

    /**
     * @return iterable<string, array{int, string, int, bool}>
     */
    public static function retryCases(): iterable
    {
        yield '429 POST retried (request was rejected, not applied)' => [429, 'POST', 1, true];
        yield '503 GET retried' => [503, 'GET', 1, true];
        yield '503 POST not retried (may have been applied)' => [503, 'POST', 1, false];
        yield '502 PATCH not retried' => [502, 'PATCH', 1, false];
        yield '500 GET not retried' => [500, 'GET', 1, false];
        yield '400 never retried' => [400, 'GET', 1, false];
        yield 'attempts exhausted' => [429, 'GET', 5, false];
    }

    #[DataProvider('retryCases')]
    public function testShouldRetry(int $status, string $method, int $attempt, bool $expected): void
    {
        self::assertSame($expected, (new RetryPolicy(maxAttempts: 5))->shouldRetry(new Response($status), $attempt, $method));
    }

    public function testRejectsZeroAttempts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RetryPolicy(maxAttempts: 0);
    }
}
