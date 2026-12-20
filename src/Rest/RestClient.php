<?php

declare(strict_types=1);

namespace KeapExit\Rest;

use KeapExit\Http\Request;
use KeapExit\Http\Response;
use KeapExit\Http\RetryPolicy;
use KeapExit\Http\Transport;

/**
 * Minimal JSON client for Keap REST v2 (https://api.keap.com/crm/rest/v2/...).
 */
final class RestClient
{
    /** @var \Closure(float): void */
    private \Closure $sleep;

    /** @var list<array{method: string, path: string, status: int}> */
    private array $log = [];

    /**
     * @param (\Closure(float): void)|null $sleep
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly Credentials $credentials,
        private readonly string $baseUrl = 'https://api.keap.com/crm',
        private readonly RetryPolicy $retryPolicy = new RetryPolicy(),
        ?\Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * @param array<string, scalar|list<scalar>|null> $query
     * @return array<mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * @param array<string, mixed>|list<mixed>|null $body
     * @param array<string, scalar|list<scalar>|null> $query
     * @return array<mixed>
     */
    public function post(string $path, ?array $body = null, array $query = []): array
    {
        return $this->send('POST', $path, $query, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, scalar|list<scalar>|null> $query
     * @return array<mixed>
     */
    public function patch(string $path, array $body, array $query = []): array
    {
        return $this->send('PATCH', $path, $query, $body);
    }

    /**
     * @param array<string, scalar|list<scalar>|null> $query
     * @return array<mixed>
     */
    public function delete(string $path, array $query = []): array
    {
        return $this->send('DELETE', $path, $query);
    }

    /**
     * @return list<array{method: string, path: string, status: int}>
     */
    public function log(): array
    {
        return $this->log;
    }

    /**
     * @param non-empty-string $method
     * @param array<string, scalar|list<scalar>|null> $query
     * @param array<mixed>|null $body
     * @return array<mixed>
     */
    private function send(string $method, string $path, array $query, ?array $body = null): array
    {
        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Path must start with "/": ' . $path);
        }
        [$authName, $authValue] = $this->credentials->header();
        $headers = [$authName => $authValue, 'Accept' => 'application/json'];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
        $request = new Request($method, rtrim($this->baseUrl, '/') . $path . self::queryString($query), $headers, $payload);

        $attempt = 1;
        while (true) {
            $response = $this->transport->send($request);
            $this->log[] = ['method' => $method, 'path' => $path, 'status' => $response->status];
            if (!$this->retryPolicy->shouldRetry($response, $attempt, $method)) {
                break;
            }
            ($this->sleep)($this->retryPolicy->delaySeconds($response, $attempt));
            $attempt++;
        }
        return self::decode($response, $method, $path);
    }

    /**
     * Keap expects repeated keys for lists (ids=1&ids=2) and RFC 3986 encoding
     * so that filter operators like "==" arrive as %3D%3D.
     *
     * @param array<string, scalar|list<scalar>|null> $query
     */
    public static function queryString(array $query): string
    {
        $parts = [];
        foreach ($query as $key => $value) {
            if ($value === null) {
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $item) {
                $parts[] = rawurlencode($key) . '=' . rawurlencode(is_bool($item) ? ($item ? 'true' : 'false') : (string) $item);
            }
        }
        return $parts === [] ? '' : '?' . implode('&', $parts);
    }

    /**
     * @return array<mixed>
     */
    private static function decode(Response $response, string $method, string $path): array
    {
        if (!$response->isSuccess()) {
            throw new KeapApiException($response->status, $method, $path, $response->body);
        }
        if (trim($response->body) === '') {
            return [];
        }
        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new KeapApiException($response->status, $method, $path, 'Invalid JSON: ' . $e->getMessage());
        }
        return is_array($data) ? $data : ['value' => $data];
    }
}
