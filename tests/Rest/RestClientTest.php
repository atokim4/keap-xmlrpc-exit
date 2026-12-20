<?php

declare(strict_types=1);

namespace KeapExit\Tests\Rest;

use KeapExit\Http\Response;
use KeapExit\Http\RetryPolicy;
use KeapExit\Rest\Credentials;
use KeapExit\Rest\KeapApiException;
use KeapExit\Rest\RestClient;
use KeapExit\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;

final class RestClientTest extends TestCase
{
    /** @var list<float> */
    private array $slept = [];

    /** @param list<Response> $responses */
    private function client(array $responses, ?Credentials $credentials = null, ?ScriptedTransport &$transport = null): RestClient
    {
        $transport = new ScriptedTransport($responses);
        return new RestClient($transport, $credentials ?? Credentials::accessToken('tok'), 'https://stub.test/crm', new RetryPolicy(maxAttempts: 3),
            function (float $s): void {
                $this->slept[] = $s;
            });
    }

    public function testGetSendsBearerAndDecodes(): void
    {
        $client = $this->client([new Response(200, [], '{"contacts":[{"id":1}]}')], null, $t);
        self::assertSame(['contacts' => [['id' => 1]]], $client->get('/rest/v2/contacts', ['page_size' => 1]));
        self::assertNotNull($t);
        self::assertSame('https://stub.test/crm/rest/v2/contacts?page_size=1', $t->requests[0]->url);
        self::assertSame('Bearer tok', $t->requests[0]->headers['Authorization']);
        self::assertNull($t->requests[0]->body);
    }

    public function testFilterOperatorsAreEncodedAndListsRepeat(): void
    {
        self::assertSame('?filter=email%3D%3Da%2Bb%40x.io&ids=1&ids=2&paid=false', RestClient::queryString([
            'filter' => 'email==a+b@x.io', 'ids' => [1, 2], 'skip' => null, 'paid' => false,
        ]));
        self::assertSame('', RestClient::queryString([]));
    }

    public function testRetriesOn429ThenSucceeds(): void
    {
        $client = $this->client([new Response(429, ['Retry-After' => '0']), new Response(429, ['Retry-After' => '2']), new Response(200, [], '{"ok":true}')]);
        self::assertSame(['ok' => true], $client->get('/rest/v2/tags'));
        self::assertSame([0.0, 2.0], $this->slept);
        self::assertSame([429, 429, 200], array_column($client->log(), 'status'));
    }

    public function testGivesUpAfterMaxAttemptsWithApiException(): void
    {
        $client = $this->client([new Response(429), new Response(429), new Response(429, [], '{"message":"Quota exceeded"}')]);
        try {
            $client->get('/rest/v2/tags');
            self::fail('expected exception');
        } catch (KeapApiException $e) {
            self::assertSame(429, $e->status);
            self::assertStringContainsString('Quota exceeded', $e->getMessage());
        }
    }

    public function testPostIsNotRetriedOn503(): void
    {
        $client = $this->client([new Response(503, [], 'upstream')]);
        $this->expectException(KeapApiException::class);
        $client->post('/rest/v2/contacts', ['given_name' => 'A']);
    }

    public function testPostBodyIsJsonAndEmptyBodyIsObject(): void
    {
        $client = $this->client([new Response(200, [], '{}'), new Response(204)], null, $t);
        $client->post('/rest/v2/contacts', ['email_addresses' => [['email' => 'a@b.co', 'field' => 'EMAIL1']], 'price' => 10.0]);
        self::assertSame([], $client->post('/rest/v2/tags/1/contacts:applyTags', []));
        self::assertNotNull($t);
        self::assertSame('{"email_addresses":[{"email":"a@b.co","field":"EMAIL1"}],"price":10.0}', $t->requests[0]->body);
        self::assertSame('{}', $t->requests[1]->body);
        self::assertSame('application/json', $t->requests[0]->headers['Content-Type']);
    }

    public function testInvalidJsonBecomesApiException(): void
    {
        $client = $this->client([new Response(200, [], '<html>')]);
        $this->expectException(KeapApiException::class);
        $this->expectExceptionMessage('Invalid JSON');
        $client->get('/rest/v2/contacts');
    }

    public function testRelativePathRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client([])->get('rest/v2/contacts');
    }

    public function testServiceKeyHeaders(): void
    {
        self::assertSame(['Authorization', 'Bearer KeapAK-abc'], Credentials::serviceKey('KeapAK-abc')->header());
        self::assertSame(['X-Keap-API-Key', 'KeapAK-abc'], Credentials::serviceKey('KeapAK-abc', true)->header());
    }

    public function testLegacyXmlRpcKeyIsRejectedForRest(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('legacy');
        Credentials::serviceKey('0123456789abcdef0123456789ABCDEF');
    }

    public function testEmptyTokenRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Credentials::accessToken('  ');
    }
}
