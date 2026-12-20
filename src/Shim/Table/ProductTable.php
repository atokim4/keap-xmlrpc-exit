<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Money\MoneyKind;
use KeapExit\Rest\KeapApiException;
use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * Product <-> /rest/v2/products. ProductPrice is a float in XML-RPC; REST v2 takes integer minor
 * units on create/update and returns a CurrencyValue {amount, currency_code} (resources/money-fields.json).
 */
final class ProductTable extends AbstractTable
{
    private const STRINGS = [
        'ProductName' => 'name', 'Sku' => 'sku', 'ShortDescription' => 'short_description', 'Description' => 'description',
        'TopHTML' => 'top_html', 'BottomHTML' => 'bottom_html',
    ];

    private const FLAGS = [
        'Taxable' => 'taxable', 'Shippable' => 'shippable', 'IsPackage' => 'is_package',
        'NeedsDigitalDelivery' => 'needs_digital_delivery', 'HideInStore' => 'storefront_hidden', 'Status' => 'active',
    ];

    private const NO_EQUIVALENT = [
        'ShippingTime' => 'REST v2 Product has no shipping time',
        'InventoryNotifiee' => 'REST v2 takes email_for_inventory_notifications (an email) on update only, not a user id',
    ];

    public function name(): string
    {
        return 'Product';
    }

    public function unmapped(): array
    {
        return self::NO_EQUIVALENT;
    }

    public function load(int $id): ?array
    {
        $product = $this->ctx->find('/rest/v2/products/' . $id);
        return $product === null ? null : $this->toLegacy($product);
    }

    public function scan(array $queryData): iterable
    {
        $filter = Pushdown::join([
            isset($queryData['ProductName']) ? Pushdown::clause('name', $queryData['ProductName'], prefix: true) : null,
            isset($queryData['Sku']) ? Pushdown::clause('sku', $queryData['Sku'], prefix: true) : null,
            isset($queryData['Id']) ? Pushdown::clause('product_id', $queryData['Id']) : null,
        ]);
        foreach ($this->ctx->each('listProducts', '/rest/v2/products', $filter === null ? [] : ['filter' => $filter]) as $product) {
            yield $this->toLegacy($product);
        }
    }

    public function create(array $values): int
    {
        $this->check($values);
        $body = $this->toRest($values, 'CreateProductRequest_Detail');
        if (!isset($body['name']) || $body['name'] === '') {
            throw ShimFault::invalidParameter('Product.ProductName is required');
        }
        // REST v2 requires price and short_description; XML-RPC defaulted them.
        $body['price'] ??= 0;
        $body['short_description'] ??= '';
        $product = $this->ctx->rest->post('/rest/v2/products', $body);
        return (int) Value::id($product['id'] ?? null);
    }

    public function update(int $id, array $values): int
    {
        $this->check($values);
        $body = $this->toRest($values, 'UpdateProductRequest_Detail');
        try {
            $this->ctx->rest->patch('/rest/v2/products/' . $id, $body, ['update_mask' => implode(',', array_keys($body))]);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('Product', $id, $e) : $e;
        }
        return $id;
    }

    public function delete(int $id): bool
    {
        try {
            $this->ctx->rest->delete('/rest/v2/products/' . $id);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('Product', $id, $e) : $e;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function check(array $values): void
    {
        $this->checkFields($values);
        $this->rejectFields($values, self::NO_EQUIVALENT + ['Id' => 'read-only in REST v2']);
        if (array_key_exists('InventoryLimit', $values)) {
            throw ShimFault::notMapped('Product', 'InventoryLimit (REST v2 inventory_limit on update only)');
        }
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function toRest(array $values, string $schema): array
    {
        $body = [];
        foreach ($values as $field => $value) {
            if (isset(self::STRINGS[$field])) {
                $body[self::STRINGS[$field]] = Value::string($value);
            } elseif (isset(self::FLAGS[$field])) {
                $body[self::FLAGS[$field]] = Value::flag($value);
            } elseif ($field === 'Weight') {
                $body['weight'] = (float) Value::string($value);
            } elseif ($field === 'ProductPrice') {
                $kind = $this->ctx->money->kindOf($schema, 'price') ?? MoneyKind::MinorUnits;
                $price = Value::string($value);
                if (!is_numeric($price)) {
                    throw ShimFault::invalidParameter('Product.ProductPrice must be a number');
                }
                $body['price'] = $this->ctx->money->fromMajor($price, $kind);
            }
        }
        return $body;
    }

    /**
     * @param array<mixed> $p
     * @return array<string, mixed>
     */
    private function toLegacy(array $p): array
    {
        $row = ['Id' => Value::id($p['id'] ?? null)];
        foreach (self::STRINGS as $legacy => $rest) {
            $row[$legacy] = is_scalar($p[$rest] ?? null) ? (string) $p[$rest] : null;
        }
        foreach (self::FLAGS as $legacy => $rest) {
            $row[$legacy] = is_bool($p[$rest] ?? null) ? (int) $p[$rest] : null;
        }
        $row['Weight'] = is_numeric($p['weight'] ?? null) ? (float) $p['weight'] : null;
        $kind = $this->ctx->money->kindOf('RestV2Product_Detail', 'price') ?? MoneyKind::CurrencyValue;
        $row['ProductPrice'] = $this->ctx->money->toMajor($p['price'] ?? null, $kind);
        $inventory = is_array($p['inventory'] ?? null) ? $p['inventory'] : [];
        $row['InventoryLimit'] = is_int($inventory['inventory_limit'] ?? null) ? $inventory['inventory_limit'] : null;
        return $row;
    }
}
