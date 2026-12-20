<?php

declare(strict_types=1);

namespace KeapExit\Rest;

/**
 * Walks a REST v2 listing and survives the "next_page_token missing on a full page"
 * failure reported on Keap's developer forum (Dec 2026, orders listing):
 *
 *  - id_keyset endpoints are always read in `order_by=id asc`; when the token is
 *    missing after a full page, the walk resumes with `{keyset field}>{last id}`
 *    (`id>` for orders, `contact_id>` for contacts, see resources/pagination.json).
 *  - every other endpoint raises PaginationGapException instead of returning a
 *    silently truncated result (the XML-RPC page loop it replaces never had this gap).
 *  - a token that repeats is treated the same way (it would loop forever).
 */
final class Paginator
{
    public function __construct(private readonly RestClient $client)
    {
    }

    /**
     * @param array<string, scalar|list<scalar>|null> $query extra query, e.g. ['filter' => 'contact_id==7']
     * @return \Generator<int, array<mixed>>
     */
    public function each(ListEndpoint $endpoint, string $path, array $query = [], int $pageSize = 1000, bool $trustMissingToken = false): \Generator
    {
        $pageSize = max(1, min($pageSize, $endpoint->maxPageSize));
        $baseFilter = isset($query['filter']) && is_string($query['filter']) && $query['filter'] !== '' ? $query['filter'] : null;
        if ($endpoint->supportsIdKeyset()) {
            if (isset($query['order_by']) && $query['order_by'] !== 'id asc' && $query['order_by'] !== 'id') {
                throw new \InvalidArgumentException($endpoint->operationId . ': keyset recovery needs order_by "id asc", got "' . (is_scalar($query['order_by']) ? (string) $query['order_by'] : 'list') . '"');
            }
            $query['order_by'] = 'id asc';
        }
        $query['page_size'] = $pageSize;
        $seenTokens = [];
        $lastId = null;
        $emitted = 0;

        while (true) {
            $page = $this->client->get($path, $query);
            $items = $page[$endpoint->itemsKey] ?? [];
            if (!is_array($items)) {
                throw new KeapApiException(200, 'GET', $path, 'Expected "' . $endpoint->itemsKey . '" to be a list');
            }
            $newOnPage = 0;
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = $item['id'] ?? null;
                if ($endpoint->supportsIdKeyset() && (is_int($id) || is_string($id))) {
                    if ($lastId !== null && self::compareIds($id, $lastId) <= 0) {
                        continue; // already emitted before a keyset resume
                    }
                    $lastId = $id;
                }
                $emitted++;
                $newOnPage++;
                yield $item;
            }
            $token = $page['next_page_token'] ?? null;
            $token = is_string($token) && $token !== '' ? $token : null;

            if ($token !== null && !isset($seenTokens[$token])) {
                $seenTokens[$token] = true;
                unset($query['filter']);
                if ($baseFilter !== null) {
                    $query['filter'] = $baseFilter;
                }
                $query['page_token'] = $token;
                continue;
            }
            if (count($items) < $pageSize && $token === null) {
                return; // a short page without a token is a normal end
            }
            if ($endpoint->supportsIdKeyset() && $lastId !== null && $newOnPage > 0) {
                unset($query['page_token']);
                $query['filter'] = ($baseFilter !== null ? $baseFilter . ';' : '') . $endpoint->keysetField . '>' . $lastId;
                $seenTokens = [];
                continue;
            }
            if ($trustMissingToken && $token === null) {
                return;
            }
            throw new PaginationGapException(sprintf(
                '%s: %s after %d items and %s offers no safe resume (strategy: %s). Narrow the query (filter by time window) or pass trustMissingToken: true to accept a possibly truncated list.',
                $endpoint->operationId,
                $token === null ? 'full page without next_page_token' : 'next_page_token repeated',
                $emitted,
                $path,
                $endpoint->strategy,
            ));
        }
    }

    private static function compareIds(int|string $a, int|string $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (int) $a <=> (int) $b;
        }
        return strcmp((string) $a, (string) $b);
    }
}
