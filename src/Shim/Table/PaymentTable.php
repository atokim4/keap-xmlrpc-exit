<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\Context;
use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * Payment, read-only, from /rest/v2/orders/{id}/payments. Payments hang off an order in REST v2,
 * so a query by InvoiceId (or ContactId) costs one order lookup plus one payments call per order;
 * without either, every order is walked (bounded by maxScan).
 */
final class PaymentTable extends AbstractTable
{
    private readonly OrderTables $orders;

    public function __construct(Context $ctx)
    {
        parent::__construct($ctx);
        $this->orders = new OrderTables($ctx);
    }

    public function name(): string
    {
        return 'Payment';
    }

    public function unmapped(): array
    {
        return [
            'UserId' => 'InvoiceOrderPayment has no user',
            'PayType' => 'InvoiceOrderPayment has no payment type',
            'RefundId' => 'only refund_invoice_payment_id, a different id',
            'ChargeId' => 'InvoiceOrderPayment has no charge id',
            'Commission' => 'only the skip_commission flag',
        ];
    }

    public function load(int $id): ?array
    {
        foreach ($this->scan([]) as $row) {
            if ($row['Id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    public function scan(array $queryData): iterable
    {
        foreach ($this->orders->orders([
            isset($queryData['InvoiceId']) ? Pushdown::clause('invoice_id', $queryData['InvoiceId']) : null,
            isset($queryData['ContactId']) ? Pushdown::clause('contact_id', $queryData['ContactId']) : null,
        ]) as $order) {
            $contact = is_array($order['contact'] ?? null) ? $order['contact'] : [];
            foreach ($this->orders->payments($order) as $p) {
                yield [
                    'Id' => Value::id($p['payment_id'] ?? $p['id'] ?? null),
                    'InvoiceId' => Value::id($p['invoice_id'] ?? $order['invoice_id'] ?? null),
                    'ContactId' => Value::id($contact['id'] ?? null),
                    'PayAmt' => $this->orders->paymentMoney($p['amount'] ?? null),
                    'PayDate' => Value::date($p['pay_time'] ?? null),
                    'PayNote' => is_string($p['note'] ?? null) ? $p['note'] : null,
                    'Synced' => is_bool($p['synced'] ?? null) ? (int) $p['synced'] : null,
                ];
            }
        }
    }

    public function create(array $values): int
    {
        throw ShimFault::notMapped('Payment', 'DataService.add (use POST /rest/v2/orders/{order_id}/payments)');
    }
}
