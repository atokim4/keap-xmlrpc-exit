<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpecRouterTest extends TestCase
{
    private static SpecRouter $router;

    public static function setUpBeforeClass(): void
    {
        $spec = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/keap-rest-v2.json'), true);
        self::assertIsArray($spec);
        self::$router = new SpecRouter($spec);
    }

    /**
     * @return iterable<string, array{string, string, string, array<string, string>}>
     */
    public static function routes(): iterable
    {
        yield 'collection' => ['GET', '/rest/v2/contacts', 'listContacts', []];
        yield 'item' => ['GET', '/rest/v2/contacts/42', 'getContact', ['contact_id' => '42']];
        yield 'custom verb' => ['POST', '/rest/v2/contacts:merge', 'mergeContacts', []];
        yield 'nested custom verb' => ['POST', '/rest/v2/tags/7/contacts:applyTags', 'applyTags', ['tag_id' => '7']];
        yield 'literal dash beats template' => ['GET', '/rest/v2/tags/-/contacts', 'listContactsAcrossTags', []];
        yield 'template after literal' => ['GET', '/rest/v2/tags/9/contacts', 'listContactsWithTagId', ['tag_id' => '9']];
        yield 'url-encoded email' => ['GET', '/rest/v2/emailAddresses/a%2Bb%40example.com/status', 'getEmailAddressStatus', ['email' => 'a+b@example.com']];
        yield 'patch' => ['PATCH', '/rest/v2/orders/3/items/4', 'updateOrderItem', ['order_id' => '3', 'order_item_id' => '4']];
        yield 'model beats id' => ['GET', '/rest/v2/contacts/model', 'retrieveContactModel', []];
    }

    /**
     * @param array<string, string> $params
     */
    #[DataProvider('routes')]
    public function testRoutesComeFromTheSpec(string $method, string $path, string $operationId, array $params): void
    {
        $match = self::$router->match($method, $path);
        self::assertNotNull($match);
        self::assertSame($operationId, $match['operationId']);
        self::assertSame($params, $match['params']);
    }

    public function testUnknownPathAndWrongVerb(): void
    {
        self::assertNull(self::$router->match('GET', '/rest/v2/nope'));
        self::assertFalse(self::$router->pathExists('/rest/v2/nope'));
        self::assertNull(self::$router->match('PUT', '/rest/v2/contacts/1'));
        self::assertTrue(self::$router->pathExists('/rest/v2/contacts/1'));
    }

    public function testSchemasAndFilterFieldsAreResolved(): void
    {
        $create = self::$router->match('POST', '/rest/v2/contacts');
        self::assertNotNull($create);
        self::assertSame(['$ref' => '#/components/schemas/CreateUpdateContactRequest'], self::$router->requestSchema($create['op']));
        self::assertSame([200, 201], self::$router->successStatuses($create['op']));

        $list = self::$router->match('GET', '/rest/v2/orders');
        self::assertNotNull($list);
        $fields = self::$router->filterFields($list['op']);
        foreach (['id', 'ids', 'contact_id', 'paid', 'invoice_id', 'product_id'] as $field) {
            self::assertContains($field, $fields);
        }
        self::assertArrayHasKey('page_token', self::$router->queryParameters($list['op']));
        self::assertNull(self::$router->responseSchema($list['op'], 204));
    }
}
