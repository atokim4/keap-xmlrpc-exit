<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use PHPUnit\Framework\TestCase;

/** In-process checks of the stub's spec gatekeeping (no HTTP server). */
final class RestV2StubTest extends TestCase
{
    private string $stateFile;
    private RestV2Stub $stub;

    private const AUTH = ['authorization' => 'Bearer t'];

    protected function setUp(): void
    {
        $this->stateFile = (string) tempnam(sys_get_temp_dir(), 'keap-stub-unit-');
        $this->stub = RestV2Stub::fromSpecFile($this->stateFile);
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
    }

    /**
     * @return array<mixed>
     */
    private function state(): array
    {
        $data = json_decode((string) file_get_contents($this->stateFile), true);
        return is_array($data) ? $data : [];
    }

    /**
     * @return array<mixed>
     */
    private static function body(StubResponse $r): array
    {
        $data = json_decode($r->body, true);
        return is_array($data) ? $data : [];
    }

    private function seedFault(array $fault): void
    {
        (new Control($this->stateFile))->handle('POST', 'fault', (string) json_encode($fault));
    }

    public function testMissingCredentialsIs401(): void
    {
        self::assertSame(401, $this->stub->handle('GET', '/crm/rest/v2/contacts', [], '')->status);
        self::assertSame(200, $this->stub->handle('GET', '/crm/rest/v2/contacts', ['x-keap-api-key' => 'KeapAK-1'], '')->status);
    }

    public function testUnknownPathIs404AndWrongVerbIs405(): void
    {
        self::assertSame(404, $this->stub->handle('GET', '/crm/rest/v2/widgets', self::AUTH, '')->status);
        self::assertSame(405, $this->stub->handle('PUT', '/crm/rest/v2/contacts/1', self::AUTH, '')->status);
    }

    public function testUndeclaredQueryParameterIs400(): void
    {
        $r = $this->stub->handle('GET', '/crm/rest/v2/contacts?limit=5', self::AUTH, '');
        self::assertSame(400, $r->status);
        self::assertStringContainsString('Unknown query parameter "limit"', self::body($r)['message']);
    }

    public function testPageSizeAboveSpecMaximumIs400(): void
    {
        $r = $this->stub->handle('GET', '/crm/rest/v2/contacts?page_size=1001', self::AUTH, '');
        self::assertSame(400, $r->status);
        self::assertStringContainsString('above maximum 1000', self::body($r)['message']);
    }

    public function testRequestBodyIsValidatedAgainstTheSpec(): void
    {
        $r = $this->stub->handle('POST', '/crm/rest/v2/tags/1/contacts:applyTags', self::AUTH, '{"contact_ids": "1"}');
        self::assertSame(400, $r->status);
        $r = $this->stub->handle('POST', '/crm/rest/v2/contacts:merge', self::AUTH, '{"contact_id":"1"}');
        self::assertSame(400, $r->status);
        self::assertStringContainsString('missing required "duplicate_contact_id"', self::body($r)['message']);
        self::assertCount(2, $this->state()['request_errors']);
    }

    public function testBrokenJsonIs400(): void
    {
        self::assertSame(400, $this->stub->handle('POST', '/crm/rest/v2/contacts', self::AUTH, '{nope')->status);
    }

    public function testOperationWithoutHandlerIs501WithOperationId(): void
    {
        $r = $this->stub->handle('GET', '/crm/rest/v2/automations', self::AUTH, '');
        self::assertSame(501, $r->status);
        self::assertStringContainsString('listAutomations', self::body($r)['message']);
    }

    public function testInjectedRateLimitCarriesRetryAfterOnce(): void
    {
        $this->seedFault(['op' => 'listContacts', 'status' => 429, 'retry_after' => '0']);
        $first = $this->stub->handle('GET', '/crm/rest/v2/contacts', self::AUTH, '');
        self::assertSame(429, $first->status);
        self::assertSame('0', $first->headers['Retry-After']);
        self::assertSame(200, $this->stub->handle('GET', '/crm/rest/v2/contacts', self::AUTH, '')->status);
    }

    public function testFullPageAlwaysHasATokenAndTheFollowingEmptyPageHasNone(): void
    {
        foreach (['a', 'b'] as $name) {
            $this->stub->handle('POST', '/crm/rest/v2/tags', self::AUTH, (string) json_encode(['name' => $name]));
        }
        $page = self::body($this->stub->handle('GET', '/crm/rest/v2/tags?page_size=2', self::AUTH, ''));
        self::assertCount(2, $page['tags']);
        self::assertArrayHasKey('next_page_token', $page);
        $next = self::body($this->stub->handle('GET', '/crm/rest/v2/tags?page_size=2&page_token=' . $page['next_page_token'], self::AUTH, ''));
        self::assertSame([], $next['tags']);
        self::assertArrayNotHasKey('next_page_token', $next);
    }

    public function testDroppedTokenFault(): void
    {
        foreach (['a', 'b'] as $name) {
            $this->stub->handle('POST', '/crm/rest/v2/tags', self::AUTH, (string) json_encode(['name' => $name]));
        }
        $this->seedFault(['op' => 'listTags', 'kind' => 'drop_next_page_token']);
        $page = self::body($this->stub->handle('GET', '/crm/rest/v2/tags?page_size=1', self::AUTH, ''));
        self::assertCount(1, $page['tags']);
        self::assertArrayNotHasKey('next_page_token', $page);
    }

    public function testBadOrderByAndBadTokenAre400(): void
    {
        self::assertSame(400, $this->stub->handle('GET', '/crm/rest/v2/orders?order_by=title%20asc', self::AUTH, '')->status);
        self::assertSame(400, $this->stub->handle('GET', '/crm/rest/v2/orders?page_token=garbage', self::AUTH, '')->status);
    }

    public function testMissingRecordsAre404(): void
    {
        self::assertSame(404, $this->stub->handle('GET', '/crm/rest/v2/contacts/99', self::AUTH, '')->status);
        self::assertSame(404, $this->stub->handle('GET', '/crm/rest/v2/emailAddresses/nobody%40example.com/status', self::AUTH, '')->status);
        self::assertSame(404, $this->stub->handle('POST', '/crm/rest/v2/orders', self::AUTH, '{"contact_id":"5","order_title":"x","order_type":"ONLINE","order_time":"2026-12-01T00:00:00Z"}')->status);
    }

    public function testManualPaymentTypeMustBeConfigured(): void
    {
        $this->stub->handle('POST', '/crm/rest/v2/contacts', self::AUTH, '{"given_name":"B"}');
        $this->stub->handle('POST', '/crm/rest/v2/orders', self::AUTH, '{"contact_id":"1","order_title":"x","order_type":"ONLINE","order_time":"2026-12-01T00:00:00Z"}');
        $r = $this->stub->handle('POST', '/crm/rest/v2/orders/1/payments', self::AUTH, '{"payment_amount":5,"apply_to_commissions":false,"payment_method_type":"Bitcoin"}');
        self::assertSame(400, $r->status);
    }

    public function testResponsesThatViolateTheSpecBecome500AndAreRecorded(): void
    {
        // A seeded contact with an integer id is exactly what the spec forbids (Contact.id is a string).
        (new Control($this->stateFile))->handle('POST', 'seed', (string) json_encode(['table' => 'contacts', 'rows' => [['id' => 5, 'given_name' => 'Bad']]]));
        $r = $this->stub->handle('GET', '/crm/rest/v2/contacts/5', self::AUTH, '');
        self::assertSame(500, $r->status);
        self::assertStringContainsString('response.id: expected string, got int', self::body($r)['message']);
        self::assertCount(1, $this->state()['stub_bugs']);
    }

    public function testQueryParsingJoinsRepeatedKeys(): void
    {
        self::assertSame(['fields' => 'a,b', 'filter' => 'x==1;y>2'], RestV2Stub::parseQuery('fields=a&fields=b&filter=x%3D%3D1%3By%3E2'));
        self::assertSame(['fields' => 'a,b'], RestV2Stub::parseQuery('fields[]=a&fields[]=b'));
    }
}
