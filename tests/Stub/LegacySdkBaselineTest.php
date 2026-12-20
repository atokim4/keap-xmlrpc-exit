<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use Infusionsoft\Infusionsoft;
use PHPUnit\Framework\TestCase;

/**
 * Baseline for the parity harness: the legacy infusionsoft/php-sdk (unmodified, XML-RPC services,
 * pointed at the stub with ->setUrl) must succeed against the XML-RPC stub. A parity row only counts
 * when this baseline call returns without an exception.
 */
final class LegacySdkBaselineTest extends TestCase
{
    private static StubServer $server;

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
    }

    private function legacy(): Infusionsoft
    {
        $sdk = new Infusionsoft(['apikey' => 'KeapAK-stub-service-account-key']);
        $sdk->setUrl(self::$server->xmlRpcUrl());
        return $sdk;
    }

    public function testContactServiceAddLoadUpdate(): void
    {
        $contacts = $this->legacy()->contacts('xml');
        $id = $contacts->add(['FirstName' => 'Ada', 'LastName' => 'Lovelace', 'Email' => 'ada@example.com']);
        self::assertSame(1, $id);
        self::assertSame(1, $contacts->update($id, ['Phone1' => '555-0100']));
        $loaded = $contacts->load($id, ['Id', 'FirstName', 'Email', 'Phone1', 'JobTitle', 'DateCreated']);
        self::assertSame('Ada', $loaded['FirstName']);
        self::assertSame('555-0100', $loaded['Phone1']);
        self::assertArrayNotHasKey('JobTitle', $loaded, 'empty fields are omitted like the legacy API');
        self::assertInstanceOf(\DateTimeInterface::class, $loaded['DateCreated']);
    }

    public function testUnknownFieldFaults(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/NoFieldFound/');
        $this->legacy()->contacts('xml')->add(['ShoeSize' => '42']);
    }

    public function testFindByEmailAndDupCheck(): void
    {
        $contacts = $this->legacy()->contacts('xml');
        $id = $contacts->add(['FirstName' => 'Ada', 'Email' => 'ada@example.com']);
        self::assertSame($id, $contacts->addWithDupCheck(['FirstName' => 'Augusta', 'Email' => 'ADA@example.com'], 'Email'));
        $found = $contacts->findByEmail('ada@example.com', ['Id', 'FirstName']);
        self::assertSame([['Id' => $id, 'FirstName' => 'Augusta']], $found);
        self::assertNotSame($id, $contacts->addWithDupCheck(['FirstName' => 'Other', 'Email' => 'ada@example.com'], 'EmailAndName'));
    }

    public function testGroupsAndMerge(): void
    {
        $sdk = $this->legacy();
        $groupId = $sdk->data()->add('ContactGroup', ['GroupName' => 'Customer']);
        $vip = $sdk->data()->add('ContactGroup', ['GroupName' => 'VIP']);
        $a = $sdk->contacts('xml')->add(['FirstName' => 'Keep']);
        $b = $sdk->contacts('xml')->add(['FirstName' => 'Drop', 'JobTitle' => 'CTO']);
        self::assertTrue($sdk->contacts('xml')->addToGroup($a, $groupId));
        self::assertTrue($sdk->contacts('xml')->addToGroup($b, $vip));
        $assigned = $sdk->data()->query('ContactGroupAssign', 10, 0, ['ContactId' => $a], ['GroupId', 'ContactGroup'], 'GroupId', true);
        self::assertSame([['GroupId' => $groupId, 'ContactGroup' => 'Customer']], $assigned);

        self::assertTrue($sdk->contacts('xml')->merge($a, $b));
        $kept = $sdk->contacts('xml')->load($a, ['FirstName', 'JobTitle', 'Groups']);
        self::assertSame(['FirstName' => 'Keep', 'JobTitle' => 'CTO', 'Groups' => $groupId . ',' . $vip], $kept);

        self::assertTrue($sdk->contacts('xml')->removeFromGroup($a, $vip));
        self::assertSame(1, $sdk->data()->count('ContactGroupAssign', ['ContactId' => $a]));
    }

    public function testDataServiceQueryOperatorsAndPaging(): void
    {
        $data = $this->legacy()->data();
        foreach (['Mary', 'Marc', 'Zoe', 'Mark'] as $name) {
            $data->add('Contact', ['FirstName' => $name, 'Email' => strtolower($name) . '@example.com']);
        }
        $page0 = $data->query('Contact', 2, 0, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true);
        $page1 = $data->query('Contact', 2, 1, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true);
        self::assertSame(['Mary', 'Marc'], array_column($page0, 'FirstName'));
        self::assertSame(['Mark'], array_column($page1, 'FirstName'));
        self::assertSame(3, $data->count('Contact', ['FirstName' => 'Mar%']));
        self::assertSame(2, $data->count('Contact', ['Id' => '~>~ 2']));
        self::assertSame(4, $data->count('Contact', ['JobTitle' => '~null~']));
        $desc = $data->query('Contact', 10, 0, ['Email' => '%@example.com'], ['FirstName'], 'FirstName', false);
        self::assertSame(['Zoe', 'Mary', 'Mark', 'Marc'], array_column($desc, 'FirstName'));
        $byField = $data->findByField('Contact', 10, 0, 'FirstName', 'Zoe', ['Id']);
        self::assertSame([['Id' => 3]], $byField);
    }

    public function testDataServiceLoadUpdateDeleteOnCommerceTables(): void
    {
        $data = $this->legacy()->data();
        $product = $data->add('Product', ['ProductName' => 'Course', 'ProductPrice' => 49.99, 'Sku' => 'CRS-1']);
        $loaded = $data->load('Product', $product, ['ProductName', 'ProductPrice']);
        self::assertSame(['ProductName' => 'Course', 'ProductPrice' => 49.99], $loaded);
        self::assertSame($product, $data->update('Product', $product, ['ProductPrice' => 59.0]));
        self::assertTrue($data->delete('Product', $product));
        $this->expectExceptionMessageMatches('/RecordNotFound/');
        $data->load('Product', $product, ['ProductName']);
    }

    public function testEmailOptInOutRules(): void
    {
        $emails = $this->legacy()->emails('xml');
        self::assertSame(0, $emails->getOptStatus('opt@example.com'));
        self::assertTrue($emails->optIn('opt@example.com', 'Signed up'));
        self::assertSame(1, $emails->getOptStatus('opt@example.com'));
        self::assertTrue($emails->optOut('opt@example.com', 'Unsubscribed'));
        self::assertFalse($emails->optIn('opt@example.com', 'Retry'), 'opt-out is not overridden');
        self::assertSame(0, $emails->getOptStatus('opt@example.com'));
    }

    public function testQueryLimitIsEnforced(): void
    {
        $this->expectExceptionMessageMatches('/Limit/');
        $this->legacy()->data()->query('Contact', 1001, 0, ['Id' => '%'], ['Id'], 'Id', true);
    }
}
