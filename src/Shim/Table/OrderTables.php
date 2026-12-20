<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Money\MoneyKind;
use KeapExit\Shim\Context;
use KeapExit\Shim\Value;

/**
 * Shared reader for the order-backed legacy tables (Job, Invoice, Payment). In REST v2 one OrderV2
 * carries what XML-RPC split into Job (the order) and Invoice (its money side), so both tables read
 * /rest/v2/orders; invoice ids are OrderV2.invoice_id.
 */
final class OrderTables
{
    public function __construct(private readonly Context $ctx)
    {
    }

    /**
     * @return array<mixed>|null
     */
    public function order(int $orderId): ?array
    {
        return $this->ctx->find('/rest/v2/orders/' . $orderId);
    }

    /**
     * @param list<string|null> $clauses
     * @return \Generator<int, array<mixed>>
     */
    public function orders(array $clauses): \Generator
    {
        $filter = Pushdown::join($clauses);
        yield from $this->ctx->each('listOrders', '/rest/v2/orders', $filter === null ? [] : ['filter' => $filter]);
    }

    /**
     * @param array<mixed> $order
     */
    public function money(array $order, string $property): ?float
    {
        $kind = $this->ctx->money->kindOf('OrderV2', $property) ?? MoneyKind::CurrencyValue;
        return $this->ctx->money->toMajor($order[$property] ?? null, $kind);
    }

    /**
     * @param array<mixed> $order
     * @return list<array<mixed>>
     */
    public function payments(array $order): array
    {
        $out = [];
        foreach ($this->ctx->each('listOrderPayments', '/rest/v2/orders/' . Value::restId($order['id'] ?? null, 'order id') . '/payments') as $payment) {
            $out[] = $payment;
        }
        return $out;
    }

    public function paymentMoney(mixed $value): ?float
    {
        $kind = $this->ctx->money->kindOf('InvoiceOrderPayment', 'amount') ?? MoneyKind::Decimal;
        return $this->ctx->money->toMajor($value, $kind);
    }
}
