<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use KeapExit\Http\CurlTransport;
use KeapExit\Rest\Credentials;
use KeapExit\Rest\EndpointCatalog;
use KeapExit\Rest\KeapApiException;
use KeapExit\Rest\PaginationGapException;
use KeapExit\Rest\Paginator;
use KeapExit\Rest\RestClient;
use PHPUnit\Framework\TestCase;

/**
 * The shim's HTTP core (RestClient, RetryPolicy, Paginator) over real HTTP against the validated stub,
 * with the failures reported on Keap's forum injected on purpose.
 */
final class ShimCoreAgainstStubTest extends TestCase
{
    private static StubServer $server;

    /** @var list<float> */
    private array $sleeps = [];

    public static function setUpBeforeClass(): void
    {
        self::$server = StubServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    protected function setUp(): void
    {
        self::$server->reset();
        $this->sleeps = [];
    }

    protected function assertPostConditions(): void
    {
        $state = self::$server->state();
        self::assertSame([], $state['stub_bugs'] ?? []);
        self::assertSame([], $state['request_errors'] ?? [], 'shim request rejected by spec validation');
    }

    private function client(): RestClient
    {
        return new RestClient(new CurlTransport(5, 2), Credentials::accessToken('t'), self::$server->baseUrl(), sleep: function (float $s): void {
            $this->sleeps[] = $s;
        });
    }

    private function seedOrders(int $n): void
    {
        self::$server->seed('contacts', [['id' => '1', 'given_name' => 'Buyer']]);
        $orders = [];
        for ($i = 1; $i <= $n; $i++) {
            $orders[] = ['id' => (string) $i, 'title' => 'Order ' . $i, 'status' => 'DRAFT', 'contact' => ['id' => '1'], 'order_type' => 'ONLINE', 'order_items' => [], 'invoice_id' => (string) $i];
        }
        self::$server->seed('orders', $orders);
    }

    public function testRetriesInjected429HonouringRetryAfterZero(): void
    {
        self::$server->fault(['op' => 'listTags', 'status' => 429, 'retry_after' => '0', 'times' => 2]);
        $page = $this->client()->get('/rest/v2/tags');
        self::assertSame([], $page['tags']);
        self::assertSame([0.0, 0.0], $this->sleeps);
    }

    public function testNonIdempotentPostIsNotRetriedOn503(): void
    {
        self::$server->fault(['op' => 'createTag', 'status' => 503]);
        try {
            $this->client()->post('/rest/v2/tags', ['name' => 'X']);
            self::fail('expected 503');
        } catch (KeapApiException $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame([], $this->sleeps);
        self::assertSame([], $this->client()->get('/rest/v2/tags')['tags'], 'nothing was created twice');
    }

    public function testOrdersWalkSurvivesADroppedNextPageToken(): void
    {
        $this->seedOrders(7);
        self::$server->fault(['op' => 'listOrders', 'kind' => 'drop_next_page_token']);
        $paginator = new Paginator($this->client());
        $ids = [];
        foreach ($paginator->each((new EndpointCatalog())->get('listOrders'), '/rest/v2/orders', [], 3) as $order) {
            $ids[] = $order['id'];
        }
        self::assertSame(['1', '2', '3', '4', '5', '6', '7'], $ids);
        $paths = array_column(self::$server->state()['log'], 'query');
        self::assertContains('id>3', array_column($paths, 'filter'), 'resumed with an id keyset');
    }

    public function testTimeWindowEndpointFailsLoudInsteadOfTruncating(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->client()->post('/rest/v2/tags', ['name' => 'T' . $i]);
        }
        self::$server->fault(['op' => 'listTags', 'kind' => 'drop_next_page_token']);
        $this->expectException(PaginationGapException::class);
        foreach ((new Paginator($this->client()))->each((new EndpointCatalog())->get('listTags'), '/rest/v2/tags', [], 2) as $_) {
        }
    }

    public function testExactMultipleOfPageSizeEndsCleanly(): void
    {
        $this->seedOrders(6);
        $count = 0;
        foreach ((new Paginator($this->client()))->each((new EndpointCatalog())->get('listOrders'), '/rest/v2/orders', [], 3) as $_) {
            $count++;
        }
        self::assertSame(6, $count);
    }
}
