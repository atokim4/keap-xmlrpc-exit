<?php

declare(strict_types=1);

namespace KeapExit\Shim;

use KeapExit\Money\MoneyNormalizer;
use KeapExit\Rest\EndpointCatalog;
use KeapExit\Rest\KeapApiException;
use KeapExit\Rest\Paginator;
use KeapExit\Rest\RestClient;

/**
 * What every table adapter shares: the REST client, the spec-derived pagination and money
 * tables, the client-side scan budget and a list of non-fatal warnings (deprecated fields used).
 */
final class Context
{
    public readonly Paginator $paginator;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        public readonly RestClient $rest,
        public readonly EndpointCatalog $endpoints = new EndpointCatalog(),
        public readonly MoneyNormalizer $money = new MoneyNormalizer(),
        public readonly int $maxScan = 50_000,
        public readonly int $pageSize = 1000,
    ) {
        $this->paginator = new Paginator($rest);
    }

    /**
     * Walks a REST v2 listing (keyset recovery and loud gaps come from Paginator).
     *
     * @param array<string, scalar|list<scalar>|null> $query
     * @return \Generator<int, array<mixed>>
     */
    public function each(string $operationId, string $path, array $query = []): \Generator
    {
        $endpoint = $this->endpoints->get($operationId);
        if ($endpoint->supportsIdKeyset()) {
            unset($query['order_by']);
        }
        yield from $this->paginator->each($endpoint, $path, $query, $this->pageSize);
    }

    /**
     * GET that maps a REST 404 to null.
     *
     * @param array<string, scalar|list<scalar>|null> $query
     * @return array<mixed>|null
     */
    public function find(string $path, array $query = []): ?array
    {
        try {
            return $this->rest->get($path, $query);
        } catch (KeapApiException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
    }

    public function warn(string $message): void
    {
        if (!in_array($message, $this->warnings, true)) {
            $this->warnings[] = $message;
        }
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }
}
