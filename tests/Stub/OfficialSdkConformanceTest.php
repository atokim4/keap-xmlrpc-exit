<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use GuzzleHttp\Client;
use Keap\Core\V2\Api\ContactApi;
use Keap\Core\V2\Api\EmailAddressApi;
use Keap\Core\V2\Api\OrdersApi;
use Keap\Core\V2\Api\ProductsApi;
use Keap\Core\V2\Api\SubscriptionsApi;
use Keap\Core\V2\Api\TagsApi;
use Keap\Core\V2\ApiException;
use Keap\Core\V2\Configuration;
use Keap\Core\V2\Model;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * The stub is only trusted if Keap's own generated PHP SDK (keap/keap-sdk, unmodified, from vendor/)
 * can talk to it: requests the SDK builds must pass the stub's spec validation, and the responses
 * the stub sends must deserialize into the SDK's models with the expected values.
 */
final class OfficialSdkConformanceTest extends TestCase
{
    private static StubServer $server;
    private static Configuration $config;
    private static Client $http;

    public static function setUpBeforeClass(): void
    {
        self::$server = StubServer::start();
        self::$config = (new Configuration())->setHost(self::$server->baseUrl())->setAccessToken('test-token');
        self::$http = new Client(['http_errors' => true]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    protected function assertPostConditions(): void
    {
        $state = self::$server->state();
        self::assertSame([], $state['stub_bugs'] ?? [], 'stub sent a response that violates the spec');
        self::assertSame([], $state['request_errors'] ?? [], 'official SDK request rejected by spec validation');
    }

    private function contacts(): ContactApi
    {
        return new ContactApi(self::$http, self::$config);
    }

    private function tags(): TagsApi
    {
        return new TagsApi(self::$http, self::$config);
    }

    public function testCreateContactDeserializesIntoSdkModel(): string
    {
        self::$server->reset();
        $request = new Model\CreateUpdateContactRequest([
            'given_name' => 'Ada',
            'family_name' => 'Lovelace',
            'email_addresses' => [new Model\EmailAddressRequest(['email' => 'ada@example.com', 'field' => 'EMAIL1'])],
            'phone_numbers' => [new Model\PhoneNumber(['number' => '555-0100', 'field' => 'PHONE1'])],
        ]);
        $contact = $this->contacts()->createContact($request);
        self::assertInstanceOf(Model\Contact::class, $contact);
        self::assertSame('Ada', $contact->getGivenName());
        self::assertSame('ada@example.com', $contact->getEmailAddresses()[0]->getEmail());
        self::assertSame('555-0100', $contact->getPhoneNumbers()[0]->getNumber());
        self::assertNotSame('', (string) $contact->getId());
        return (string) $contact->getId();
    }

    #[Depends('testCreateContactDeserializesIntoSdkModel')]
    public function testGetContactWithFieldSelection(string $id): void
    {
        $contact = $this->contacts()->getContact($id, ['given_name', 'email_addresses']);
        self::assertSame('Ada', $contact->getGivenName());
        self::assertNull($contact->getFamilyName(), 'fields= limits the response');
    }

    #[Depends('testCreateContactDeserializesIntoSdkModel')]
    public function testUpdateContactWithUpdateMask(string $id): void
    {
        $patch = new Model\CreateUpdateContactRequest(['family_name' => 'Byron', 'given_name' => 'Ignored']);
        $contact = $this->contacts()->updateContact($id, $patch, ['family_name']);
        self::assertSame('Byron', $contact->getFamilyName());
        self::assertSame('Ada', $contact->getGivenName(), 'update_mask keeps unlisted properties');
    }

    #[Depends('testCreateContactDeserializesIntoSdkModel')]
    public function testDuplicateOptionUpdatesExistingContact(string $id): void
    {
        $request = new Model\CreateUpdateContactRequest([
            'given_name' => 'Augusta',
            'email_addresses' => [new Model\EmailAddressRequest(['email' => 'ADA@example.com', 'field' => 'EMAIL1'])],
        ]);
        $contact = $this->contacts()->createContact($request, null, 'Email');
        self::assertSame($id, (string) $contact->getId());
        self::assertSame('Augusta', $contact->getGivenName());
    }

    public function testListContactsFilterAndPaging(): void
    {
        self::$server->reset();
        foreach (['mary@example.com' => 'Mary', 'marc@example.com' => 'Marc', 'zoe@example.com' => 'Zoe'] as $email => $name) {
            $this->contacts()->createContact(new Model\CreateUpdateContactRequest([
                'given_name' => $name,
                'email_addresses' => [new Model\EmailAddressRequest(['email' => $email, 'field' => 'EMAIL1'])],
            ]));
        }
        $page = $this->contacts()->listContacts(null, 'given_name==Mar*', 'id asc', 1);
        self::assertInstanceOf(Model\ListContactsResponse::class, $page);
        self::assertCount(1, $page->getContacts());
        self::assertSame('Mary', $page->getContacts()[0]->getGivenName());
        $next = $this->contacts()->listContacts(null, 'given_name==Mar*', 'id asc', 1, $page->getNextPageToken());
        self::assertSame('Marc', $next->getContacts()[0]->getGivenName());
        $last = $this->contacts()->listContacts(null, 'given_name==Mar*', 'id asc', 1, $next->getNextPageToken());
        self::assertSame([], $last->getContacts());
        self::assertNull($last->getNextPageToken());

        $byEmail = $this->contacts()->listContacts(null, 'email==zoe@example.com');
        self::assertSame('Zoe', $byEmail->getContacts()[0]->getGivenName());
    }

    public function testUndocumentedFilterFieldIsRejectedAsApiException(): void
    {
        try {
            $this->contacts()->listContacts(null, 'shoe_size==42');
            self::fail('expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getCode());
        }
        self::$server->reset(); // the 400 is intended; clear it from request_errors
    }

    public function testMergeAndDeleteContacts(): void
    {
        self::$server->reset();
        $a = $this->contacts()->createContact(new Model\CreateUpdateContactRequest(['given_name' => 'Keep']));
        $b = $this->contacts()->createContact(new Model\CreateUpdateContactRequest(['given_name' => 'Drop', 'job_title' => 'CTO']));
        $merged = $this->contacts()->mergeContacts(new Model\MergeContactRequest(['contact_id' => (string) $a->getId(), 'duplicate_contact_id' => (string) $b->getId()]));
        self::assertSame('Keep', $merged->getGivenName());
        self::assertSame('CTO', $merged->getJobTitle(), 'empty fields are filled from the duplicate');
        $this->contacts()->deleteContact((string) $a->getId());
        try {
            $this->contacts()->getContact((string) $a->getId());
            self::fail('deleted contact still readable');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    public function testTagLifecycle(): void
    {
        self::$server->reset();
        $contact = $this->contacts()->createContact(new Model\CreateUpdateContactRequest([
            'given_name' => 'Tagged',
            'email_addresses' => [new Model\EmailAddressRequest(['email' => 'tagged@example.com', 'field' => 'EMAIL1'])],
        ]));
        $tag = $this->tags()->createTag(new Model\CreateUpdateTagRequest(['name' => 'Customer', 'description' => 'paid once']));
        self::assertInstanceOf(Model\Tag::class, $tag);
        self::assertInstanceOf(\DateTime::class, $tag->getCreateTime());

        $applied = $this->tags()->applyTags((string) $tag->getId(), new Model\ApplyRemoveTagRequest(['contact_ids' => [(string) $contact->getId()]]));
        self::assertSame(['SUCCESS'], array_values($applied->getResults()));

        $forContact = $this->contacts()->listTagsForContact((string) $contact->getId());
        self::assertSame('Customer', $forContact->getTags()[0]->getTag()->getName());

        $tagged = $this->tags()->listContactsWithTagId((string) $tag->getId());
        self::assertSame('tagged@example.com', $tagged->getContacts()[0]->getEmail());

        self::assertSame([(string) $tag->getId()], $this->contacts()->getContact((string) $contact->getId())->getTagIds());

        $this->tags()->removeTags((string) $tag->getId(), new Model\ApplyRemoveTagRequest(['contact_ids' => [(string) $contact->getId()]]));
        self::assertSame([], $this->tags()->listContactsWithTagId((string) $tag->getId())->getContacts());
        self::assertSame('Customer', $this->tags()->getTag((string) $tag->getId())->getName());
        self::assertSame('Customer', $this->tags()->listTags('name==Customer')->getTags()[0]->getName());
    }

    public function testEmailOptStatus(): void
    {
        self::$server->reset();
        $this->contacts()->createContact(new Model\CreateUpdateContactRequest([
            'email_addresses' => [new Model\EmailAddressRequest(['email' => 'opt@example.com', 'field' => 'EMAIL1'])],
        ]));
        $api = new EmailAddressApi(self::$http, self::$config);
        $status = $api->getEmailAddressStatus('opt@example.com');
        self::assertInstanceOf(Model\RestEmailAddressStatus::class, $status);
        self::assertFalse($status->getOptedIn());

        $in = $api->updateEmailAddressOptStatus('opt@example.com', new Model\UpdateEmailAddress(['opted_in' => true, 'reason' => 'Signed up on checkout']));
        self::assertTrue($in->getOptedIn());
        self::assertSame('SINGLE_OPT_IN', $in->getStatus());

        $out = $api->updateEmailAddressOptStatus('opt@example.com', new Model\UpdateEmailAddress(['opted_in' => false, 'reason' => 'Unsubscribed']));
        self::assertFalse($out->getOptedIn());
        $again = $api->updateEmailAddressOptStatus('opt@example.com', new Model\UpdateEmailAddress(['opted_in' => true, 'reason' => 'retry']));
        self::assertFalse($again->getOptedIn(), 'an opt-out is not overridden through the API');
    }

    public function testOrderProductAndPaymentFlow(): void
    {
        self::$server->reset();
        $contact = $this->contacts()->createContact(new Model\CreateUpdateContactRequest(['given_name' => 'Buyer']));
        $products = new ProductsApi(self::$http, self::$config);
        $product = $products->createProduct(new Model\CreateProductRequestDetail(['name' => 'Course', 'price' => 4999, 'short_description' => 'Video course', 'sku' => 'CRS-1']));
        self::assertSame(4999, $product->getPrice()->getAmount());
        self::assertSame('Course', $products->getProduct((string) $product->getId())->getName());
        self::assertSame('CRS-1', $products->listProducts('sku==CRS*')->getProducts()[0]->getSku());

        $orders = new OrdersApi(self::$http, self::$config);
        $order = $orders->createOrder(new Model\RestCreateOrderRequest([
            'contact_id' => (string) $contact->getId(),
            'order_title' => 'Course order',
            'order_type' => 'OFFLINE',
            'order_time' => new \DateTime('2026-12-01T10:00:00Z'),
            'order_items' => [new Model\CreateOrderItemRequest(['product_id' => (string) $product->getId(), 'quantity' => 2])],
        ]));
        self::assertInstanceOf(Model\OrderV2::class, $order);
        self::assertSame(9998, $order->getTotal()->getAmount());

        $item = $orders->createOrderItem((string) $order->getId(), new Model\CreateOrderItemRequest(['name' => 'Shipping', 'quantity' => 1, 'price_per_unit' => 5.5, 'item_type' => 'SHIPPING']));
        self::assertSame(550, $item->getPricePerUnit()->getAmount());

        $payment = $orders->createPaymentForAnOrder((string) $order->getId(), new Model\RestCreatePaymentRequest(['payment_amount' => 105.48, 'apply_to_commissions' => false, 'payment_method_type' => 'Check']));
        self::assertEqualsWithDelta(105.48, $payment->getPaymentAmount(), 0.0001);

        $reloaded = $orders->getOrder((string) $order->getId());
        self::assertSame('PAID', $reloaded->getStatus());
        self::assertSame(0, $reloaded->getTotalDue()->getAmount());

        $payments = $orders->listOrderPayments((string) $order->getId());
        self::assertCount(1, $payments->getInvoiceOrderPayments());
        self::assertSame('APPROVED', $payments->getInvoiceOrderPayments()[0]->getPayStatus());

        $list = $orders->listOrders('contact_id==' . $contact->getId() . ';paid==true', 'id asc', 10);
        self::assertSame((string) $order->getId(), (string) $list->getOrders()[0]->getId());
    }

    public function testSeededSubscriptionsRoundTrip(): void
    {
        self::$server->reset();
        self::$server->seed('subscriptions', [
            ['id' => '7', 'contact_id' => '3', 'product_id' => '2', 'subscription_plan_id' => '4', 'active' => true, 'billing_amount' => 19.0, 'billing_cycle' => 'MONTH', 'billing_frequency' => 1, 'start_date' => '2026-01-01', 'next_bill_date' => '2027-01-01'],
            ['id' => '8', 'contact_id' => '5', 'active' => false],
        ]);
        $api = new SubscriptionsApi(self::$http, self::$config);
        $sub = $api->getSubscription('7');
        self::assertInstanceOf(Model\Subscription::class, $sub);
        self::assertTrue($sub->getActive());
        self::assertSame('2027-01-01', $sub->getNextBillDate()?->format('Y-m-d'));
        $list = $api->listSubscriptions('contact_id==3');
        self::assertCount(1, $list->getSubscriptions());
    }
}
