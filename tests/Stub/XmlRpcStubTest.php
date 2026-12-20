<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use KeapExit\XmlRpc\Codec;
use KeapExit\XmlRpc\Fault;
use PHPUnit\Framework\TestCase;

final class XmlRpcStubTest extends TestCase
{
    private string $stateFile;
    private XmlRpcStub $stub;
    private Codec $codec;

    protected function setUp(): void
    {
        $this->stateFile = (string) tempnam(sys_get_temp_dir(), 'keap-xmlrpc-unit-');
        $this->stub = new XmlRpcStub($this->stateFile);
        $this->codec = new Codec();
    }

    protected function tearDown(): void
    {
        @unlink($this->stateFile);
    }

    /**
     * @param list<mixed> $params
     */
    private function call(string $method, array $params, array $headers = []): mixed
    {
        $response = $this->stub->handle($this->codec->encodeCall($method, $params), $headers);
        self::assertSame(200, $response->status, 'XML-RPC faults travel with HTTP 200');
        return $this->codec->decodeResponse($response->body);
    }

    private function expectFault(string $pattern): void
    {
        $this->expectException(Fault::class);
        $this->expectExceptionMessageMatches($pattern);
    }

    public function testMissingKeyWithoutHeaderFaults(): void
    {
        $this->expectFault('/InvalidKey/');
        $this->call('DataService.count', ['', 'Contact', []]);
    }

    public function testHeaderAuthAcceptsPlaceholderKey(): void
    {
        self::assertSame(0, $this->call('DataService.count', ['', 'Contact', []], ['x-keap-api-key' => 'KeapAK-1']));
    }

    public function testUnknownMethodFaults(): void
    {
        $this->expectFault('/No such handler: ContactService.explode/');
        $this->call('ContactService.explode', ['k']);
    }

    public function testUnknownTableFaults(): void
    {
        $this->expectFault('/Invalid table name: Widgets/');
        $this->call('DataService.add', ['k', 'Widgets', ['A' => 1]]);
    }

    public function testCustomFieldsWithUnderscoreAreAccepted(): void
    {
        $id = $this->call('DataService.add', ['k', 'Contact', ['FirstName' => 'A', '_Tier' => 'Gold']]);
        self::assertSame(['_Tier' => 'Gold'], $this->call('DataService.load', ['k', 'Contact', $id, ['_Tier']]));
    }

    public function testWrongParameterTypesFault(): void
    {
        $this->expectFault('/Expected int at parameter 2/');
        $this->call('ContactService.load', ['k', 'abc', ['Id']]);
    }

    public function testDatesRoundTripAsDateTime(): void
    {
        $id = $this->call('ContactService.add', ['k', ['FirstName' => 'A', 'Birthday' => new \DateTimeImmutable('1990-05-01 00:00:00')]]);
        $loaded = $this->call('ContactService.load', ['k', $id, ['Birthday']]);
        self::assertInstanceOf(\DateTimeInterface::class, $loaded['Birthday']);
        self::assertSame('1990-05-01', $loaded['Birthday']->format('Y-m-d'));
        self::assertSame(1, $this->call('DataService.count', ['k', 'Contact', ['Birthday' => '~<~ 1991-01-01']]));
    }

    public function testMalformedXmlBecomesFault(): void
    {
        $response = $this->stub->handle('<methodCall><oops', []);
        $this->expectException(Fault::class);
        $this->codec->decodeResponse($response->body);
    }

    public function testInvoiceTableQueriesWithNotEqual(): void
    {
        $this->call('DataService.add', ['k', 'Invoice', ['ContactId' => 1, 'InvoiceTotal' => 10.5, 'PayStatus' => 0]]);
        $this->call('DataService.add', ['k', 'Invoice', ['ContactId' => 2, 'InvoiceTotal' => 20.0, 'PayStatus' => 1]]);
        $rows = $this->call('DataService.query', ['k', 'Invoice', 10, 0, ['ContactId' => '~<>~ 2'], ['Id', 'InvoiceTotal'], 'Id', true]);
        self::assertSame([['Id' => 1, 'InvoiceTotal' => 10.5]], $rows);
    }
}
