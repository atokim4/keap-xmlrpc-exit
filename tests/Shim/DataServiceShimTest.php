<?php

declare(strict_types=1);

namespace KeapExit\Tests\Shim;

use KeapExit\Rest\PaginationGapException;
use KeapExit\Shim\ShimFault;
use PHPUnit\Framework\Attributes\DataProvider;

final class DataServiceShimTest extends StubTestCase
{
    private function seedPeople(): void
    {
        $data = $this->shim()->data();
        foreach (['Mary', 'Marc', 'Zoe', 'Mark'] as $name) {
            $data->add('Contact', ['FirstName' => $name, 'Email' => strtolower($name) . '@example.com']);
        }
    }

    public function testQueryWildcardPagingAndCount(): void
    {
        $this->seedPeople();
        $data = $this->shim()->data();
        self::assertSame(['Mary', 'Marc'], array_column($data->query('Contact', 2, 0, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true), 'FirstName'));
        self::assertSame(['Mark'], array_column($data->query('Contact', 2, 1, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true), 'FirstName'));
        self::assertSame(3, $data->count('Contact', ['FirstName' => 'Mar%']));
        $filters = array_column(array_column(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listContacts'), 'query'), 'filter');
        self::assertContains('given_name==Mar*', $filters, 'trailing % became a REST prefix filter');
    }

    public function testComparisonsAndNullAreClientSide(): void
    {
        $this->seedPeople();
        $data = $this->shim()->data();
        self::assertSame(2, $data->count('Contact', ['Id' => '~>~ 2']));
        self::assertSame(4, $data->count('Contact', ['JobTitle' => '~null~']));
        self::assertSame(3, $data->count('Contact', ['FirstName' => '~<>~ Zoe']));
        $filters = array_column(array_column(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listContacts'), 'query'), 'filter');
        self::assertContains('contact_id>2', $filters, 'id comparisons are pushed down');
    }

    public function testInfixWildcardIsNotPushedDownButStillAnswered(): void
    {
        $this->seedPeople();
        $data = $this->shim()->data();
        self::assertSame(['Zoe', 'Mary', 'Mark', 'Marc'], array_column($data->query('Contact', 10, 0, ['Email' => '%@example.com'], ['FirstName'], 'FirstName', false), 'FirstName'));
        $list = array_values(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listContacts'));
        self::assertArrayNotHasKey('filter', $list[0]['query']);
    }

    public function testIdOrderedFirstPageStopsReadingEarly(): void
    {
        $data = $this->shim()->data();
        for ($i = 1; $i <= 9; $i++) {
            $data->add('Contact', ['FirstName' => 'P' . $i]);
        }
        $paged = $this->shim(pageSize: 2);
        self::assertSame([['Id' => 1], ['Id' => 2], ['Id' => 3]], $paged->data()->query('Contact', 3, 0, [], ['Id'], 'Id', true));
        self::assertCount(2, array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listContacts'), 'two pages of 2, not all five');
        self::assertSame([['Id' => 9], ['Id' => 8]], $paged->data()->query('Contact', 2, 0, [], ['Id'], 'Id', false), 'descending still reads everything');
    }

    public function testFindByField(): void
    {
        $this->seedPeople();
        self::assertSame([['Id' => 3]], $this->shim()->data()->findByField('Contact', 10, 0, 'FirstName', 'Zoe', ['Id']));
    }

    /**
     * @return iterable<string, array{\Closure, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'limit too big' => [static fn ($d) => $d->query('Contact', 1001, 0, [], ['Id']), 'InvalidParameter'];
        yield 'limit zero' => [static fn ($d) => $d->query('Contact', 0, 0, [], ['Id']), 'InvalidParameter'];
        yield 'negative page' => [static fn ($d) => $d->query('Contact', 10, -1, [], ['Id']), 'InvalidParameter'];
        yield 'unknown table' => [static fn ($d) => $d->query('Shoe', 10, 0, [], ['Id']), 'InvalidParameter'];
        yield 'legacy table not mapped' => [static fn ($d) => $d->query('Lead', 10, 0, [], ['Id']), 'NotMapped'];
        yield 'unknown field' => [static fn ($d) => $d->query('Contact', 10, 0, [], ['ShoeSize']), 'NoFieldFound'];
        yield 'unknown order field' => [static fn ($d) => $d->query('Contact', 10, 0, [], ['Id'], 'ShoeSize'), 'NoFieldFound'];
        yield 'custom field' => [static fn ($d) => $d->query('Contact', 10, 0, ['_Color' => 'red'], ['Id']), 'NotMapped'];
        yield 'unmapped query field' => [static fn ($d) => $d->count('Contact', ['Password' => 'x']), 'NoRestEquivalent'];
        yield 'app setting (atlas: partial)' => [static fn ($d) => $d->getAppSetting('Contact', 'optiontypes'), 'NotMapped'];
        yield 'bad record id' => [static fn ($d) => $d->load('Contact', 'abc', ['Id']), 'InvalidParameter'];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidCallsFaultLikeXmlRpc(\Closure $call, string $code): void
    {
        try {
            $call($this->shim()->data());
            self::fail('expected ' . $code);
        } catch (ShimFault $e) {
            self::assertSame($code, $e->faultCode, $e->getMessage());
        }
    }

    public function testScanBudgetStopsUnboundedClientSideQueries(): void
    {
        $this->seedPeople();
        $this->expectExceptionMessageMatches('/^\[QueryTooBroad\]/');
        $this->shim(maxScan: 3)->data()->query('Contact', 10, 0, ['Email' => '%example%'], ['Id']);
    }

    public function testContactWalkSurvivesADroppedNextPageTokenViaContactIdKeyset(): void
    {
        $this->seedPeople();
        static::$server->fault(['op' => 'listContacts', 'kind' => 'drop_next_page_token']);
        $rows = $this->shim(pageSize: 2)->data()->query('Contact', 10, 0, [], ['Id']);
        self::assertSame([1, 2, 3, 4], array_column($rows, 'Id'));
        $filters = array_column(array_column(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listContacts'), 'query'), 'filter');
        self::assertContains('contact_id>2', $filters, 'resumed with the R19 keyset');
    }

    public function testTagWalkWithADroppedTokenFailsLoudInsteadOfTruncating(): void
    {
        $data = $this->shim()->data();
        foreach (['A', 'B', 'C'] as $n) {
            $data->add('ContactGroup', ['GroupName' => $n]);
        }
        static::$server->fault(['op' => 'listTags', 'kind' => 'drop_next_page_token']);
        $this->expectException(PaginationGapException::class);
        $this->shim(pageSize: 2)->data()->count('ContactGroup', []);
    }

    public function testRetriesA429WithRetryAfterZeroTransparently(): void
    {
        $this->seedPeople();
        static::$server->fault(['op' => 'listContacts', 'status' => 429, 'retry_after' => '0', 'times' => 2]);
        self::assertSame(4, $this->shim()->data()->count('Contact', []));
    }

    public function testContactGroupCrud(): void
    {
        $data = $this->shim()->data();
        $id = $data->add('ContactGroup', ['GroupName' => 'VIP', 'GroupDescription' => 'Top buyers']);
        self::assertSame(['GroupName' => 'VIP', 'GroupDescription' => 'Top buyers'], $data->load('ContactGroup', $id, ['GroupName', 'GroupDescription', 'GroupCategoryId']));
        self::assertSame($id, $data->update('ContactGroup', $id, ['GroupName' => 'VIP buyers']));
        self::assertSame([['Id' => $id]], $data->query('ContactGroup', 10, 0, ['GroupName' => 'VIP%'], ['Id']));
        self::assertTrue($data->delete('ContactGroup', $id));
        $this->expectExceptionMessageMatches('/RecordNotFound/');
        $data->load('ContactGroup', $id, ['GroupName']);
    }

    public function testGroupNameWithACommaIsMatchedClientSide(): void
    {
        $data = $this->shim()->data();
        $data->add('ContactGroup', ['GroupName' => 'Leads, warm']);
        $data->add('ContactGroup', ['GroupName' => 'Leads']);
        self::assertSame([['GroupName' => 'Leads, warm']], $data->query('ContactGroup', 10, 0, ['GroupName' => 'Leads, warm'], ['GroupName']));
        $list = array_values(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listTags'));
        self::assertArrayNotHasKey('filter', $list[0]['query'], "',' is the REST set separator, never pushed down");
    }

    public function testContactGroupAssignByContactByGroupAndUnfiltered(): void
    {
        $shim = $this->shim();
        $customer = $shim->data()->add('ContactGroup', ['GroupName' => 'Customer']);
        $vip = $shim->data()->add('ContactGroup', ['GroupName' => 'VIP']);
        $a = $shim->contacts('xml')->add(['FirstName' => 'A']);
        $b = $shim->contacts('xml')->add(['FirstName' => 'B']);
        $shim->contacts('xml')->addToGroup($a, $customer);
        $shim->contacts('xml')->addToGroup($a, $vip);
        $shim->contacts('xml')->addToGroup($b, $vip);
        $data = $shim->data();
        self::assertSame([['GroupId' => $customer, 'ContactGroup' => 'Customer'], ['GroupId' => $vip, 'ContactGroup' => 'VIP']], $data->query('ContactGroupAssign', 10, 0, ['ContactId' => $a], ['GroupId', 'ContactGroup'], 'GroupId', true));
        self::assertSame([['ContactId' => $a], ['ContactId' => $b]], $data->query('ContactGroupAssign', 10, 0, ['GroupId' => $vip], ['ContactId'], 'ContactId', true));
        self::assertSame(3, $data->count('ContactGroupAssign', []));
        self::assertSame(0, $data->count('ContactGroupAssign', ['ContactId' => 99]));
        $row = $data->query('ContactGroupAssign', 1, 0, ['ContactId' => $b], ['DateCreated']);
        self::assertInstanceOf(\DateTimeImmutable::class, $row[0]['DateCreated']);
    }

    public function testProductCrudWithMoneyInMajorUnits(): void
    {
        $data = $this->shim()->data();
        $id = $data->add('Product', ['ProductName' => 'Course', 'ProductPrice' => 49.99, 'Sku' => 'CRS-1', 'Taxable' => 1, 'Weight' => 0.5]);
        $stored = static::$server->state()['tables']['products'][(string) $id];
        self::assertSame(4999, $stored['price']['amount'], 'float 49.99 became 4999 minor units, not 4998');
        self::assertSame(['ProductName' => 'Course', 'ProductPrice' => 49.99, 'Taxable' => 1, 'Weight' => 0.5], $data->load('Product', $id, ['ProductName', 'ProductPrice', 'Taxable', 'Weight']));
        $data->update('Product', $id, ['ProductPrice' => '0.1', 'Status' => 0]);
        self::assertSame(['ProductPrice' => 0.1, 'Status' => 0], $data->load('Product', $id, ['ProductPrice', 'Status']));
        self::assertSame([['Id' => $id]], $data->query('Product', 10, 0, ['Sku' => 'CRS%'], ['Id']));
        self::assertTrue($data->delete('Product', $id));
        $this->expectExceptionMessageMatches('/RecordNotFound/');
        $data->delete('Product', $id);
    }

    public function testProductFieldsWithoutRestEquivalent(): void
    {
        $data = $this->shim()->data();
        try {
            $data->add('Product', ['ProductName' => 'X', 'ShippingTime' => '2 days']);
            self::fail('expected NoRestEquivalent');
        } catch (ShimFault $e) {
            self::assertSame('NoRestEquivalent', $e->faultCode);
        }
        $this->expectExceptionMessageMatches('/InvalidParameter.*ProductPrice/');
        $data->add('Product', ['ProductName' => 'X', 'ProductPrice' => 'free']);
    }

    /**
     * One order with two items and one payment, created through REST like a checkout would.
     *
     * @return array{order: int, invoice: int, contact: int}
     */
    private function seedOrder(): array
    {
        $rest = $this->rest();
        $contact = $this->shim()->contacts('xml')->add(['FirstName' => 'Buyer', 'Email' => 'buyer@example.com']);
        $product = $this->shim()->data()->add('Product', ['ProductName' => 'Course', 'ProductPrice' => 30]);
        $order = $rest->post('/rest/v2/orders', ['contact_id' => (string) $contact, 'order_title' => 'Spring sale', 'order_type' => 'ONLINE', 'order_time' => '2026-12-01T10:00:00Z',
            'order_items' => [['product_id' => (string) $product, 'quantity' => 2]]]);
        $rest->post('/rest/v2/orders/' . $order['id'] . '/payments', ['payment_amount' => 25.50, 'apply_to_commissions' => false, 'payment_method_type' => 'Cash', 'notes' => 'deposit']);
        return ['order' => (int) $order['id'], 'invoice' => (int) $order['invoice_id'], 'contact' => $contact];
    }

    public function testJobInvoiceAndPaymentReadsFromOneOrder(): void
    {
        $ids = $this->seedOrder();
        $data = $this->shim()->data();
        self::assertSame(['Id' => $ids['order'], 'JobTitle' => 'Spring sale', 'ContactId' => $ids['contact'], 'OrderType' => 'Online', 'ProductId' => 1],
            $data->load('Job', $ids['order'], ['Id', 'JobTitle', 'ContactId', 'OrderType', 'ProductId']));
        self::assertSame([['Id' => $ids['invoice'], 'InvoiceTotal' => 60.0, 'TotalPaid' => 25.5, 'TotalDue' => 34.5, 'PayStatus' => 0]],
            $data->query('Invoice', 10, 0, ['ContactId' => $ids['contact']], ['Id', 'InvoiceTotal', 'TotalPaid', 'TotalDue', 'PayStatus']));
        self::assertSame([['InvoiceId' => $ids['invoice'], 'PayAmt' => 25.5, 'PayNote' => 'deposit', 'ContactId' => $ids['contact']]],
            $data->query('Payment', 10, 0, ['InvoiceId' => $ids['invoice']], ['InvoiceId', 'PayAmt', 'PayNote', 'ContactId']));
        self::assertSame(['InvoiceTotal' => 60.0], $data->load('Invoice', $ids['invoice'], ['InvoiceTotal']));
    }

    public function testOrderTablesAreReadOnlyAndUnmappedFieldsFail(): void
    {
        $data = $this->shim()->data();
        try {
            $data->add('Job', ['JobTitle' => 'x']);
            self::fail('Job add');
        } catch (ShimFault $e) {
            self::assertSame('NotMapped', $e->faultCode);
        }
        try {
            $data->query('Payment', 10, 0, [], ['PayType']);
            self::fail('PayType');
        } catch (ShimFault $e) {
            self::assertSame('NoRestEquivalent', $e->faultCode);
        }
        $this->expectExceptionMessageMatches('/RecordNotFound/');
        $data->load('Invoice', 77, ['Id']);
    }
}
