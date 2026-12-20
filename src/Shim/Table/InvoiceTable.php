<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\Context;
use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * Invoice, read-only, from /rest/v2/orders (OrderV2.invoice_id, total, total_paid, total_due).
 * PayStatus: 1 when the order status is PAID, else 0.
 */
final class InvoiceTable extends AbstractTable
{
    private readonly OrderTables $orders;

    public function __construct(Context $ctx)
    {
        parent::__construct($ctx);
        $this->orders = new OrderTables($ctx);
    }

    public function name(): string
    {
        return 'Invoice';
    }

    public function unmapped(): array
    {
        return [
            'CreditStatus' => 'OrderV2.credit_status is a string with no documented mapping to the legacy integer',
            'RefundStatus' => 'OrderV2.refund_status is a string with no documented mapping to the legacy integer',
            'PayPlanStatus' => 'OrderV2.payment_plan has no status integer',
            'InvoiceType' => 'no OrderV2 property',
            'Description' => 'no OrderV2 property',
            'ProductSold' => 'derive from OrderV2.order_items',
        ];
    }

    public function load(int $id): ?array
    {
        foreach ($this->orders->orders([Pushdown::clause('invoice_id', $id)]) as $order) {
            if (Value::id($order['invoice_id'] ?? null) === $id) {
                return $this->toLegacy($order);
            }
        }
        return null;
    }

    public function scan(array $queryData): iterable
    {
        foreach ($this->orders->orders([
            isset($queryData['Id']) ? Pushdown::clause('invoice_id', $queryData['Id']) : null,
            isset($queryData['JobId']) ? Pushdown::clause('id', $queryData['JobId'], ordered: true) : null,
            isset($queryData['ContactId']) ? Pushdown::clause('contact_id', $queryData['ContactId']) : null,
        ]) as $order) {
            yield $this->toLegacy($order);
        }
    }

    public function create(array $values): int
    {
        throw ShimFault::notMapped('Invoice', 'DataService.add (invoices come with orders: POST /rest/v2/orders)');
    }

    /**
     * @param array<mixed> $o
     * @return array<string, mixed>
     */
    private function toLegacy(array $o): array
    {
        $contact = is_array($o['contact'] ?? null) ? $o['contact'] : [];
        return [
            'Id' => Value::id($o['invoice_id'] ?? null),
            'JobId' => Value::id($o['id'] ?? null),
            'ContactId' => Value::id($contact['id'] ?? null),
            'DateCreated' => Value::date($o['creation_time'] ?? null),
            'LastUpdated' => Value::date($o['modification_time'] ?? null),
            'InvoiceTotal' => $this->orders->money($o, 'total'),
            'TotalPaid' => $this->orders->money($o, 'total_paid'),
            'TotalDue' => $this->orders->money($o, 'total_due'),
            'PayStatus' => ($o['status'] ?? null) === 'PAID' ? 1 : 0,
            'PromoCode' => is_string($o['promo_code'] ?? null) ? $o['promo_code'] : null,
            'LeadAffiliateId' => Value::id($o['lead_affiliate_id'] ?? null),
            'AffiliateId' => Value::id($o['sales_affiliate_id'] ?? null),
            'Synced' => is_bool($o['synced'] ?? null) ? (int) $o['synced'] : null,
        ];
    }
}
