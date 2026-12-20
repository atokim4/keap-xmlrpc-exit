<?php

declare(strict_types=1);

namespace KeapExit\Tests\Rest;

use KeapExit\Http\Response;
use KeapExit\Rest\Credentials;
use KeapExit\Rest\EndpointCatalog;
use KeapExit\Rest\ListEndpoint;
use KeapExit\Rest\PaginationGapException;
use KeapExit\Rest\Paginator;
use KeapExit\Rest\RestClient;
use KeapExit\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;

final class PaginatorTest extends TestCase
{
    private ScriptedTransport $transport;

    /**
     * @param list<array<string, mixed>> $pages
     */
    private function paginator(array $pages): Paginator
    {
        $this->transport = new ScriptedTransport(array_map(
            static fn (array $p): Response => new Response(200, [], json_encode($p, JSON_THROW_ON_ERROR)),
            $pages,
        ));
        return new Paginator(new RestClient($this->transport, Credentials::accessToken('t'), 'https://stub.test/crm'));
    }

    /** @return list<array<string, int>> */
    private static function rows(int ...$ids): array
    {
        return array_map(static fn (int $id): array => ['id' => $id], $ids);
    }

    private static function orders(): ListEndpoint
    {
        return new ListEndpoint('listOrders', '/rest/v2/orders', 'orders', 'id_keyset', ['id', 'order_time']);
    }

    private static function query(string $url): string
    {
        return rawurldecode((string) parse_url($url, PHP_URL_QUERY));
    }

    public function testFollowsTokensToTheEnd(): void
    {
        $p = $this->paginator([
            ['orders' => self::rows(1, 2), 'next_page_token' => 'A'],
            ['orders' => self::rows(3), 'next_page_token' => ''],
        ]);
        self::assertSame([1, 2, 3], array_column(iterator_to_array($p->each(self::orders(), '/rest/v2/orders', [], 2), false), 'id'));
        self::assertSame('order_by=id asc&page_size=2&page_token=A', self::query($this->transport->requests[1]->url));
    }

    public function testMissingTokenOnFullPageResumesWithIdKeyset(): void
    {
        $p = $this->paginator([
            ['orders' => self::rows(10, 11), 'next_page_token' => 'A'],
            ['orders' => self::rows(12, 13)],              // token missing: the reported gap
            ['orders' => self::rows(14)],                  // keyset page
        ]);
        $ids = array_column(iterator_to_array($p->each(self::orders(), '/rest/v2/orders', ['filter' => 'contact_id==7'], 2), false), 'id');
        self::assertSame([10, 11, 12, 13, 14], $ids);
        self::assertSame('order_by=id asc&page_size=2&filter=contact_id==7;id>13', self::query($this->transport->requests[2]->url));
    }

    public function testKeysetSkipsRowsAlreadyEmitted(): void
    {
        $p = $this->paginator([
            ['orders' => self::rows(1, 2)],
            ['orders' => self::rows(2, 3)], // server overlaps one row
            ['orders' => []],
        ]);
        self::assertSame([1, 2, 3], array_column(iterator_to_array($p->each(self::orders(), '/rest/v2/orders', [], 2), false), 'id'));
    }

    public function testKeysetIgnoredByServerDoesNotLoopForever(): void
    {
        $p = $this->paginator([
            ['orders' => self::rows(1, 2)],
            ['orders' => self::rows(1, 2)], // id> filter ignored
        ]);
        $this->expectException(PaginationGapException::class);
        iterator_to_array($p->each(self::orders(), '/rest/v2/orders', [], 2), false);
    }

    public function testExactMultipleOfPageSizeEndsCleanlyOnKeysetEndpoint(): void
    {
        $p = $this->paginator([['orders' => self::rows(1, 2)], ['orders' => []]]);
        self::assertCount(2, iterator_to_array($p->each(self::orders(), '/rest/v2/orders', [], 2), false));
        self::assertCount(2, $this->transport->requests);
    }

    public function testNonKeysetEndpointThrowsInsteadOfTruncating(): void
    {
        $contacts = new ListEndpoint('listContacts', '/rest/v2/contacts', 'contacts', 'time_window', ['id'], ['start_update_time']);
        $p = $this->paginator([['contacts' => self::rows(1, 2)]]);
        try {
            iterator_to_array($p->each($contacts, '/rest/v2/contacts', [], 2), false);
            self::fail('expected gap');
        } catch (PaginationGapException $e) {
            self::assertStringContainsString('listContacts', $e->getMessage());
            self::assertStringContainsString('after 2 items', $e->getMessage());
        }
    }

    public function testTrustMissingTokenOptIn(): void
    {
        $contacts = new ListEndpoint('listContacts', '/rest/v2/contacts', 'contacts', 'none');
        $p = $this->paginator([['contacts' => self::rows(1, 2)]]);
        self::assertCount(2, iterator_to_array($p->each($contacts, '/rest/v2/contacts', [], 2, true), false));
    }

    public function testRepeatedTokenIsAGapNotALoop(): void
    {
        $tags = new ListEndpoint('listTags', '/rest/v2/tags', 'tags', 'none');
        $p = $this->paginator([
            ['tags' => self::rows(1, 2), 'next_page_token' => 'X'],
            ['tags' => self::rows(3, 4), 'next_page_token' => 'X'],
        ]);
        $this->expectException(PaginationGapException::class);
        $this->expectExceptionMessage('repeated');
        iterator_to_array($p->each($tags, '/rest/v2/tags', [], 2), false);
    }

    public function testCallerOrderConflictingWithKeysetIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($this->paginator([])->each(self::orders(), '/rest/v2/orders', ['order_by' => 'order_time desc']), false);
    }

    public function testPageSizeClampedToSpecMaximum(): void
    {
        $p = $this->paginator([['orders' => []]]);
        iterator_to_array($p->each(self::orders(), '/rest/v2/orders', [], 5000), false);
        self::assertStringContainsString('page_size=1000', $this->transport->requests[0]->url);
    }

    public function testCatalogFromSpecHasTheSixKeysetEndpoints(): void
    {
        $catalog = new EndpointCatalog();
        $keyset = array_keys(array_filter($catalog->all(), static fn (ListEndpoint $e): bool => $e->supportsIdKeyset()));
        sort($keyset);
        // R12's five `id>` endpoints plus listContacts via its own `contact_id>` filter (R19)
        self::assertSame(['listAffiliate', 'listCategoryDiscounts', 'listContacts', 'listOrders', 'listPayments', 'listSubscriptions'], $keyset);
        self::assertSame('contact_id', $catalog->get('listContacts')->keysetField);
        self::assertSame('id', $catalog->get('listOrders')->keysetField);
        // listReferrals documents contact_id> too, but that is the referred contact, not the listed row
        self::assertFalse($catalog->get('listReferrals')->supportsIdKeyset());
        // listProducts has product_id comparisons but cannot be ordered by id
        self::assertFalse($catalog->get('listProducts')->supportsIdKeyset());
        self::assertCount(60, $catalog->all());
        self::assertSame('contacts', $catalog->get('listContacts')->itemsKey);
    }

    public function testKeysetResumeUsesTheEndpointsOwnField(): void
    {
        $contacts = new ListEndpoint('listContacts', '/rest/v2/contacts', 'contacts', 'id_keyset', ['id'], [], 1000, 'contact_id');
        $p = $this->paginator([
            ['contacts' => [['id' => '1'], ['id' => '2']]],
            ['contacts' => [['id' => '3']]],
        ]);
        $ids = array_column(iterator_to_array($p->each($contacts, '/rest/v2/contacts', ['filter' => 'given_name==A*'], 2), false), 'id');
        self::assertSame(['1', '2', '3'], $ids);
        self::assertStringContainsString('filter=given_name%3D%3DA%2A%3Bcontact_id%3E2', $this->transport->requests[1]->url);
    }

    public function testBadKeysetFieldIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ListEndpoint('x', '/x', 'x', 'id_keyset', [], [], 1000, 'id; drop');
    }

    public function testUnknownOperationThrows(): void
    {
        $this->expectException(\OutOfBoundsException::class);
        (new EndpointCatalog())->get('listUnicorns');
    }
}
