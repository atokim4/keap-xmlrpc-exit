<?php

declare(strict_types=1);

namespace KeapExit\Tests\Parity;

use KeapExit\Rest\RestClient;

/**
 * The parity suite. Every `run` closure only uses the public API that infusionsoft/php-sdk 1.6.8
 * and the shim share, so each one is literally the same legacy code on both sides.
 */
final class Scenarios
{
    /**
     * @return list<Scenario>
     */
    public static function all(): array
    {
        $contactFields = ['Id', 'FirstName', 'LastName', 'Email', 'EmailAddress2', 'Phone1', 'JobTitle', 'DateCreated'];
        $seedContactWithEmail = static function (object $api): int {
            /** @var \Infusionsoft\Infusionsoft|\KeapExit\Shim\Infusionsoft $api */
            return (int) $api->contacts('xml')->add(['FirstName' => 'Opt', 'Email' => 'opt@example.com']);
        };
        $people = static function (object $api): void {
            /** @var \Infusionsoft\Infusionsoft|\KeapExit\Shim\Infusionsoft $api */
            foreach (['Mary', 'Marc', 'Zoe', 'Mark'] as $name) {
                $api->data()->add('Contact', ['FirstName' => $name, 'Email' => strtolower($name) . '@example.com', 'LastName' => $name === 'Zoe' ? 'Adams' : 'Smith']);
            }
        };

        return [
            new Scenario('contact add then load', 'round-trip', ['ContactService.add', 'ContactService.load'], static function (object $api) use ($contactFields): mixed {
                $id = $api->contacts('xml')->add(['FirstName' => 'Ada', 'LastName' => 'Lovelace', 'Email' => 'ada@example.com', 'Phone1' => '555-0100']);
                return [$id, $api->contacts('xml')->load($id, $contactFields)];
            }),
            new Scenario('contact update one field', 'round-trip', ['ContactService.update', 'ContactService.load'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['FirstName' => 'Ada', 'JobTitle' => 'Analyst']);
                return [$api->contacts('xml')->update($id, ['JobTitle' => 'Countess']), $api->contacts('xml')->load($id, ['FirstName', 'JobTitle'])];
            }),
            new Scenario('update Email keeps EmailAddress2 and phones', 'round-trip', ['ContactService.update', 'ContactService.load'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['Email' => 'old@example.com', 'EmailAddress2' => 'keep@example.com', 'Phone1' => '555-0100', 'Phone2' => '555-0200']);
                $api->contacts('xml')->update($id, ['Email' => 'new@example.com', 'Phone2' => '']);
                return $api->contacts('xml')->load($id, ['Email', 'EmailAddress2', 'Phone1', 'Phone2']);
            }),
            new Scenario('US billing and shipping address', 'round-trip', ['ContactService.add', 'ContactService.load'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['StreetAddress1' => '1 Main St', 'City' => 'Phoenix', 'State' => 'AZ', 'PostalCode' => '85001', 'Country' => 'USA',
                    'Address2Street1' => '9 Dock Rd', 'City2' => 'Tempe', 'State2' => 'AZ', 'Country2' => 'USA', 'ZipFour1' => '1234']);
                return $api->contacts('xml')->load($id, ['StreetAddress1', 'City', 'State', 'PostalCode', 'Country', 'Address2Street1', 'City2', 'State2', 'Country2', 'ZipFour1']);
            }),
            new Scenario('birthday, owner and company id', 'round-trip', ['ContactService.add', 'DataService.load'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['FirstName' => 'Ada', 'Birthday' => '1815-12-10', 'OwnerID' => 7, 'CompanyID' => 12]);
                $row = $api->data()->load('Contact', $id, ['Birthday', 'OwnerID', 'CompanyID']);
                $row['Birthday'] = $row['Birthday'] instanceof \DateTimeInterface ? $row['Birthday']->format('Y-m-d') : $row['Birthday'];
                return $row;
            }),
            new Scenario('findByEmail', 'round-trip', ['ContactService.findByEmail'], static function (object $api): mixed {
                $api->contacts('xml')->add(['FirstName' => 'Other', 'Email' => 'other@example.com']);
                $api->contacts('xml')->add(['FirstName' => 'Ada', 'Email' => 'ada@example.com']);
                return $api->contacts('xml')->findByEmail('ada@example.com', ['Id', 'FirstName']);
            }),
            new Scenario('addWithDupCheck Email updates the match', 'round-trip', ['ContactService.addWithDupCheck', 'ContactService.load'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['FirstName' => 'Ada', 'Email' => 'ada@example.com']);
                $again = $api->contacts('xml')->addWithDupCheck(['FirstName' => 'Augusta', 'Email' => 'ADA@example.com'], 'Email');
                return [$id === $again, $api->contacts('xml')->load($id, ['FirstName'])];
            }),
            new Scenario('addWithDupCheck EmailAndName creates on name mismatch', 'round-trip', ['ContactService.addWithDupCheck'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['FirstName' => 'Ada', 'LastName' => 'L', 'Email' => 'ada@example.com']);
                return [$api->contacts('xml')->addWithDupCheck(['FirstName' => 'Ada', 'LastName' => 'L', 'Email' => 'ada@example.com'], 'EmailAndName') === $id,
                    $api->contacts('xml')->addWithDupCheck(['FirstName' => 'Other', 'Email' => 'ada@example.com'], 'EmailAndName') === $id];
            }),
            new Scenario('groups: create, tag, Groups field', 'round-trip', ['DataService.add', 'ContactService.addToGroup', 'ContactService.load'], static function (object $api): mixed {
                $customer = $api->data()->add('ContactGroup', ['GroupName' => 'Customer']);
                $vip = $api->data()->add('ContactGroup', ['GroupName' => 'VIP']);
                $id = $api->contacts('xml')->add(['FirstName' => 'Ada']);
                return [$api->contacts('xml')->addToGroup($id, $vip), $api->contacts('xml')->addToGroup($id, $customer), $api->contacts('xml')->addToGroup($id, $vip),
                    $api->contacts('xml')->load($id, ['Groups'])];
            }),
            new Scenario('ContactGroupAssign by ContactId and by GroupId', 'round-trip', ['DataService.query', 'DataService.count'], static function (object $api): mixed {
                $g1 = $api->data()->add('ContactGroup', ['GroupName' => 'Customer']);
                $g2 = $api->data()->add('ContactGroup', ['GroupName' => 'VIP']);
                $a = $api->contacts('xml')->add(['FirstName' => 'A']);
                $b = $api->contacts('xml')->add(['FirstName' => 'B']);
                $api->contacts('xml')->addToGroup($a, $g1);
                $api->contacts('xml')->addToGroup($a, $g2);
                $api->contacts('xml')->addToGroup($b, $g2);
                return [
                    $api->data()->query('ContactGroupAssign', 10, 0, ['ContactId' => $a], ['GroupId', 'ContactGroup'], 'GroupId', true),
                    $api->data()->query('ContactGroupAssign', 10, 0, ['GroupId' => $g2], ['ContactId', 'ContactGroup'], 'ContactId', false),
                    $api->data()->count('ContactGroupAssign', ['ContactGroup' => 'VIP']),
                ];
            }),
            new Scenario('removeFromGroup', 'round-trip', ['ContactService.removeFromGroup', 'DataService.count'], static function (object $api): mixed {
                $g = $api->data()->add('ContactGroup', ['GroupName' => 'Trial']);
                $id = $api->contacts('xml')->add(['FirstName' => 'A']);
                $api->contacts('xml')->addToGroup($id, $g);
                return [$api->contacts('xml')->removeFromGroup($id, $g), $api->data()->count('ContactGroupAssign', ['ContactId' => $id]), $api->contacts('xml')->load($id, ['Groups', 'FirstName'])];
            }),
            new Scenario('merge keeps first, fills blanks, unions groups', 'round-trip', ['ContactService.merge', 'ContactService.load'], static function (object $api): mixed {
                $g1 = $api->data()->add('ContactGroup', ['GroupName' => 'A']);
                $g2 = $api->data()->add('ContactGroup', ['GroupName' => 'B']);
                $keep = $api->contacts('xml')->add(['FirstName' => 'Keep']);
                $drop = $api->contacts('xml')->add(['FirstName' => 'Drop', 'JobTitle' => 'CTO']);
                $api->contacts('xml')->addToGroup($keep, $g1);
                $api->contacts('xml')->addToGroup($drop, $g2);
                return [$api->contacts('xml')->merge($keep, $drop), $api->contacts('xml')->load($keep, ['FirstName', 'JobTitle', 'Groups']), $api->data()->count('Contact', [])];
            }),
            new Scenario('query prefix wildcard with paging', 'round-trip', ['DataService.query'], static function (object $api) use ($people): mixed {
                $people($api);
                return [
                    $api->data()->query('Contact', 2, 0, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true),
                    $api->data()->query('Contact', 2, 1, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true),
                    $api->data()->query('Contact', 2, 2, ['FirstName' => 'Mar%'], ['Id', 'FirstName'], 'Id', true),
                ];
            }),
            new Scenario('count with comparison, null and not-equal operators', 'round-trip', ['DataService.count'], static function (object $api) use ($people): mixed {
                $people($api);
                return [$api->data()->count('Contact', ['Id' => '~>~ 2']), $api->data()->count('Contact', ['Id' => '~<=~ 2']), $api->data()->count('Contact', ['JobTitle' => '~null~']),
                    $api->data()->count('Contact', ['LastName' => '~<>~ Smith']), $api->data()->count('Contact', ['FirstName' => 'Mar%', 'LastName' => 'Smith'])];
            }),
            new Scenario('query infix wildcard, descending order', 'round-trip', ['DataService.query'], static function (object $api) use ($people): mixed {
                $people($api);
                return [$api->data()->query('Contact', 10, 0, ['Email' => '%@example.com'], ['FirstName', 'LastName'], 'FirstName', false),
                    $api->data()->query('Contact', 10, 0, ['Email' => '%ar%'], ['Id'], 'LastName', true)];
            }),
            new Scenario('findByField', 'round-trip', ['DataService.findByField'], static function (object $api) use ($people): mixed {
                $people($api);
                return [$api->data()->findByField('Contact', 10, 0, 'LastName', 'Smith', ['Id', 'FirstName']), $api->data()->findByField('Contact', 1, 1, 'LastName', 'Smith', ['FirstName'])];
            }),
            new Scenario('product add, load, update, query, delete', 'round-trip', ['DataService.add', 'DataService.load', 'DataService.update', 'DataService.query', 'DataService.delete'], static function (object $api): mixed {
                $data = $api->data();
                $id = $data->add('Product', ['ProductName' => 'Course', 'ProductPrice' => 49.99, 'Sku' => 'CRS-1', 'ShortDescription' => 'Video course']);
                $first = $data->load('Product', $id, ['ProductName', 'ProductPrice', 'Sku', 'ShortDescription']);
                $data->update('Product', $id, ['ProductPrice' => 59.0, 'ProductName' => 'Course v2']);
                $second = $data->query('Product', 10, 0, ['Sku' => 'CRS%'], ['Id', 'ProductName', 'ProductPrice'], 'Id', true);
                return [$first, $second, $data->delete('Product', $id), $data->count('Product', [])];
            }),
            new Scenario('product price rounding (0.1 + 0.2 class of floats)', 'round-trip', ['DataService.add', 'DataService.load'], static function (object $api): mixed {
                $out = [];
                foreach ([0.1, 19.99, 0.29, 1234.56, 0.0] as $price) {
                    $id = $api->data()->add('Product', ['ProductName' => 'P' . $price, 'ProductPrice' => $price]);
                    $out[] = $api->data()->load('Product', $id, ['ProductPrice']);
                }
                return $out;
            }),
            new Scenario('group rename and lookup', 'round-trip', ['DataService.update', 'DataService.query', 'DataService.load'], static function (object $api): mixed {
                $id = $api->data()->add('ContactGroup', ['GroupName' => 'Leads', 'GroupDescription' => 'Cold']);
                $api->data()->update('ContactGroup', $id, ['GroupName' => 'Leads (warm)']);
                return [$api->data()->query('ContactGroup', 10, 0, ['GroupName' => 'Leads%'], ['Id', 'GroupName', 'GroupDescription'], 'Id', true), $api->data()->load('ContactGroup', $id, ['GroupName'])];
            }),
            new Scenario('group name containing a comma', 'round-trip', ['DataService.add', 'DataService.query'], static function (object $api): mixed {
                $api->data()->add('ContactGroup', ['GroupName' => 'Leads, warm']);
                $api->data()->add('ContactGroup', ['GroupName' => 'Leads']);
                return $api->data()->query('ContactGroup', 10, 0, ['GroupName' => 'Leads, warm'], ['Id', 'GroupName'], 'Id', true);
            }),
            new Scenario('opt in, opt out, opt-out not overridden', 'round-trip', ['APIEmailService.optIn', 'APIEmailService.optOut', 'APIEmailService.getOptStatus'], static function (object $api) use ($seedContactWithEmail): mixed {
                $seedContactWithEmail($api);
                $e = $api->emails('xml');
                return [$e->getOptStatus('opt@example.com'), $e->optIn('opt@example.com', 'Form'), $e->getOptStatus('opt@example.com'),
                    $e->optOut('opt@example.com', 'Unsubscribed'), $e->optIn('opt@example.com', 'Again'), $e->getOptStatus('opt@example.com')];
            }),
            new Scenario('job header read', 'read-seeded', ['DataService.load', 'DataService.query'], static function (object $api): mixed {
                return [$api->data()->load('Job', 1, ['Id', 'JobTitle', 'ContactId', 'OrderType', 'ProductId']), $api->data()->query('Job', 10, 0, ['ContactId' => 1], ['Id', 'JobTitle'], 'Id', true)];
            }, self::seedLegacyOrder(...), self::seedRestOrder(...)),
            new Scenario('invoice totals read', 'read-seeded', ['DataService.query', 'DataService.load'], static function (object $api): mixed {
                return [$api->data()->query('Invoice', 10, 0, ['ContactId' => 1], ['Id', 'JobId', 'ContactId', 'InvoiceTotal', 'TotalPaid', 'TotalDue', 'PayStatus'], 'Id', true),
                    $api->data()->load('Invoice', 1, ['InvoiceTotal'])];
            }, self::seedLegacyOrder(...), self::seedRestOrder(...)),
            new Scenario('payments of an invoice', 'read-seeded', ['DataService.query'], static function (object $api): mixed {
                return $api->data()->query('Payment', 10, 0, ['InvoiceId' => 1], ['InvoiceId', 'ContactId', 'PayAmt', 'PayNote'], 'Id', true);
            }, self::seedLegacyOrder(...), self::seedRestOrder(...)),
            new Scenario('load missing contact', 'fault', ['ContactService.load'], static fn (object $api): mixed => $api->contacts('xml')->load(99, ['Id'])),
            new Scenario('unknown field on add', 'fault', ['ContactService.add'], static fn (object $api): mixed => $api->contacts('xml')->add(['ShoeSize' => '42'])),
            new Scenario('query limit above 1000', 'fault', ['DataService.query'], static fn (object $api): mixed => $api->data()->query('Contact', 1001, 0, ['Id' => '%'], ['Id'], 'Id', true)),
            new Scenario('unknown table', 'fault', ['DataService.query'], static fn (object $api): mixed => $api->data()->query('Shoe', 10, 0, [], ['Id'], 'Id', true)),
            new Scenario('addToGroup with a missing group', 'fault', ['ContactService.addToGroup'], static function (object $api): mixed {
                $id = $api->contacts('xml')->add(['FirstName' => 'A']);
                return $api->contacts('xml')->addToGroup($id, 77);
            }),
            new Scenario('invalid dupCheckType', 'fault', ['ContactService.addWithDupCheck'], static fn (object $api): mixed => $api->contacts('xml')->addWithDupCheck(['Email' => 'a@example.com'], 'Phone')),
            new Scenario('update a deleted product', 'fault', ['DataService.update'], static function (object $api): mixed {
                $id = $api->data()->add('Product', ['ProductName' => 'Gone', 'ProductPrice' => 1.0]);
                $api->data()->delete('Product', $id);
                return $api->data()->update('Product', $id, ['ProductName' => 'Back']);
            }),
        ];
    }

    /** XML-RPC side: the order facts as legacy rows (Job, Invoice, Payment). */
    public static function seedLegacyOrder(\Infusionsoft\Infusionsoft $sdk): void
    {
        $sdk->contacts('xml')->add(['FirstName' => 'Buyer', 'Email' => 'buyer@example.com']);
        $sdk->data()->add('Product', ['ProductName' => 'Course', 'ProductPrice' => 30.0]);
        $sdk->data()->add('Job', ['JobTitle' => 'Spring sale', 'ContactId' => 1, 'OrderType' => 'Online', 'ProductId' => 1]);
        $sdk->data()->add('Invoice', ['ContactId' => 1, 'JobId' => 1, 'InvoiceTotal' => 60.0, 'TotalPaid' => 25.5, 'TotalDue' => 34.5, 'PayStatus' => 0]);
        $sdk->data()->add('Payment', ['InvoiceId' => 1, 'ContactId' => 1, 'PayAmt' => 25.5, 'PayNote' => 'deposit']);
    }

    /** REST side: the same facts through the order endpoints (2 x 30.00 item, 25.50 paid). */
    public static function seedRestOrder(RestClient $rest, \KeapExit\Shim\Infusionsoft $shim): void
    {
        $shim->contacts('xml')->add(['FirstName' => 'Buyer', 'Email' => 'buyer@example.com']);
        $shim->data()->add('Product', ['ProductName' => 'Course', 'ProductPrice' => 30.0]);
        $rest->post('/rest/v2/orders', ['contact_id' => '1', 'order_title' => 'Spring sale', 'order_type' => 'ONLINE', 'order_time' => '2026-12-01T10:00:00Z',
            'order_items' => [['product_id' => '1', 'quantity' => 2]]]);
        $rest->post('/rest/v2/orders/1/payments', ['payment_amount' => 25.5, 'apply_to_commissions' => false, 'payment_method_type' => 'Cash', 'notes' => 'deposit']);
    }
}
