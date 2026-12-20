<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\Context;
use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * Job (legacy order header), read-only, from /rest/v2/orders. Orders are created with
 * InvoiceService.createBlankOrder/addOrderItem in XML-RPC and POST /rest/v2/orders in REST v2;
 * DataService writes to Job are not translated.
 */
final class JobTable extends AbstractTable
{
    /** ShippingInformation (spec) has no middle name: ShipMiddleName stays empty. */
    private const SHIPPING = ['ShipFirstName' => 'given_name', 'ShipLastName' => 'family_name', 'ShipCompany' => 'company', 'ShipPhone' => 'phone_number'];

    private const SHIPPING_ADDRESS = [
        'ShipStreet1' => ['line1'], 'ShipStreet2' => ['line2'], 'ShipCity' => ['locality'], 'ShipState' => ['region', 'region_code'],
        'ShipZip' => ['postal_code', 'zip_code'], 'ShipCountry' => ['country', 'country_code'],
    ];

    private readonly OrderTables $orders;

    public function __construct(Context $ctx)
    {
        parent::__construct($ctx);
        $this->orders = new OrderTables($ctx);
    }

    public function name(): string
    {
        return 'Job';
    }

    public function unmapped(): array
    {
        return [
            'ShipMiddleName' => 'ShippingInformation has no middle name',
            'JobRecurringId' => 'REST v2 OrderV2 does not link the subscription that created it',
            'JobStatus' => 'no OrderV2 property; status is DRAFT/SENT/VIEWED/PAID',
            'OrderStatus' => 'legacy integer status has no documented mapping to OrderV2.status',
        ];
    }

    public function scanIsIdOrdered(): bool
    {
        return true; // listContacts / listOrders are walked as id keysets (order_by id asc)
    }

    public function load(int $id): ?array
    {
        $order = $this->orders->order($id);
        return $order === null ? null : $this->toLegacy($order);
    }

    public function scan(array $queryData): iterable
    {
        foreach ($this->orders->orders([
            isset($queryData['Id']) ? Pushdown::clause('id', $queryData['Id'], ordered: true) : null,
            isset($queryData['ContactId']) ? Pushdown::clause('contact_id', $queryData['ContactId']) : null,
            isset($queryData['ProductId']) ? Pushdown::clause('product_id', $queryData['ProductId']) : null,
        ]) as $order) {
            yield $this->toLegacy($order);
        }
    }

    public function create(array $values): int
    {
        throw ShimFault::notMapped('Job', 'DataService.add (create orders with InvoiceService.createBlankOrder -> POST /rest/v2/orders)');
    }

    /**
     * @param array<mixed> $o
     * @return array<string, mixed>
     */
    private function toLegacy(array $o): array
    {
        $contact = is_array($o['contact'] ?? null) ? $o['contact'] : [];
        $items = is_array($o['order_items'] ?? null) ? $o['order_items'] : [];
        $first = is_array($items[0] ?? null) ? $items[0] : [];
        $product = is_array($first['product'] ?? null) ? $first['product'] : [];
        $ship = is_array($o['shipping_information'] ?? null) ? $o['shipping_information'] : [];
        $row = [
            'Id' => Value::id($o['id'] ?? null),
            'JobTitle' => is_string($o['title'] ?? null) ? $o['title'] : null,
            'ContactId' => Value::id($contact['id'] ?? null),
            'JobNotes' => is_string($o['notes'] ?? null) ? $o['notes'] : null,
            'DateCreated' => Value::date($o['creation_time'] ?? null),
            'StartDate' => Value::date($o['order_time'] ?? null),
            'DueDate' => Value::date($o['due_time'] ?? null),
            'LastUpdated' => Value::date($o['modification_time'] ?? null),
            'OrderType' => is_string($o['order_type'] ?? null) ? ucfirst(strtolower($o['order_type'])) : null,
            // XML-RPC kept the first product on the job header; REST v2 lists every item.
            'ProductId' => Value::id($product['id'] ?? null),
        ];
        foreach (self::SHIPPING as $legacy => $rest) {
            $row[$legacy] = is_scalar($ship[$rest] ?? null) ? (string) $ship[$rest] : null;
        }
        $address = is_array($ship['address'] ?? null) ? $ship['address'] : [];
        foreach (self::SHIPPING_ADDRESS as $legacy => $candidates) {
            $row[$legacy] = null;
            foreach ($candidates as $rest) {
                if (is_scalar($address[$rest] ?? null) && (string) $address[$rest] !== '') {
                    $row[$legacy] = (string) $address[$rest];
                    break;
                }
            }
        }
        return $row;
    }
}
