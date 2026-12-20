<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * Contact <-> /rest/v2/contacts. Flat XML-RPC fields become slot-keyed lists in REST v2
 * (Email -> email_addresses[EMAIL1], Phone2 -> phone_numbers[PHONE2], City2 -> addresses[SHIPPING]...).
 *
 * Updates that touch one slot re-send the whole list built from the CURRENT contact, so writing
 * Email never wipes EmailAddress2 (REST v2 PATCH with update_mask replaces the list property).
 */
final class ContactTable extends AbstractTable
{
    public const SCALARS = [
        'FirstName' => 'given_name', 'LastName' => 'family_name', 'MiddleName' => 'middle_name',
        'Nickname' => 'preferred_name', 'Title' => 'prefix', 'Suffix' => 'suffix', 'JobTitle' => 'job_title',
        'Website' => 'website', 'SpouseName' => 'spouse_name', 'ContactType' => 'contact_type',
        'ReferralCode' => 'referral_code', 'TimeZone' => 'time_zone', 'Language' => 'preferred_locale',
        'AssistantName' => 'assistant_name', 'AssistantPhone' => 'assistant_phone', 'BillingInformation' => 'billing_information',
    ];

    public const IDS = ['OwnerID' => 'owner_id', 'LeadSourceId' => 'leadsource_id'];

    public const DATES = ['Birthday' => 'birth_date', 'Anniversary' => 'anniversary_date'];

    /** Read-only in REST v2 (legacy => REST). */
    public const READ_ONLY = [
        'Id' => 'id', 'DateCreated' => 'create_time', 'LastUpdated' => 'update_time', 'CreatedBy' => 'created_by',
        'LastUpdatedBy' => 'last_updated_by', 'AccountId' => 'account_id', 'Groups' => 'tag_ids', 'Company' => 'company',
    ];

    public const EMAILS = ['Email' => 'EMAIL1', 'EmailAddress2' => 'EMAIL2', 'EmailAddress3' => 'EMAIL3'];

    /** legacy field => [slot, REST property] */
    public const PHONES = [
        'Phone1' => ['PHONE1', 'number'], 'Phone1Ext' => ['PHONE1', 'extension'], 'Phone1Type' => ['PHONE1', 'type'],
        'Phone2' => ['PHONE2', 'number'], 'Phone2Ext' => ['PHONE2', 'extension'], 'Phone2Type' => ['PHONE2', 'type'],
        'Phone3' => ['PHONE3', 'number'], 'Phone3Ext' => ['PHONE3', 'extension'], 'Phone3Type' => ['PHONE3', 'type'],
        'Phone4' => ['PHONE4', 'number'], 'Phone4Ext' => ['PHONE4', 'extension'], 'Phone4Type' => ['PHONE4', 'type'],
        'Phone5' => ['PHONE5', 'number'], 'Phone5Ext' => ['PHONE5', 'extension'], 'Phone5Type' => ['PHONE5', 'type'],
    ];

    public const FAXES = [
        'Fax1' => ['FAX1', 'number'], 'Fax1Type' => ['FAX1', 'type'],
        'Fax2' => ['FAX2', 'number'], 'Fax2Type' => ['FAX2', 'type'],
    ];

    public const ADDRESSES = [
        'StreetAddress1' => ['BILLING', 'line1'], 'StreetAddress2' => ['BILLING', 'line2'], 'City' => ['BILLING', 'locality'],
        'State' => ['BILLING', 'region'], 'PostalCode' => ['BILLING', 'postal_code'], 'ZipFour1' => ['BILLING', 'zip_four'], 'Country' => ['BILLING', 'country'],
        'Address2Street1' => ['SHIPPING', 'line1'], 'Address2Street2' => ['SHIPPING', 'line2'], 'City2' => ['SHIPPING', 'locality'],
        'State2' => ['SHIPPING', 'region'], 'PostalCode2' => ['SHIPPING', 'postal_code'], 'ZipFour2' => ['SHIPPING', 'zip_four'], 'Country2' => ['SHIPPING', 'country'],
        'Address3Street1' => ['OTHER', 'line1'], 'Address3Street2' => ['OTHER', 'line2'], 'City3' => ['OTHER', 'locality'],
        'State3' => ['OTHER', 'region'], 'PostalCode3' => ['OTHER', 'postal_code'], 'ZipFour3' => ['OTHER', 'zip_four'], 'Country3' => ['OTHER', 'country'],
    ];

    /** No REST v2 Contact property (legacy field => why). */
    public const NO_EQUIVALENT = [
        'Password' => 'REST v2 Contact has no password property',
        'Username' => 'REST v2 Contact has no username property',
        'Validated' => 'REST v2 Contact has no validated flag',
        'Leadsource' => 'REST v2 links a lead source by id only; use LeadSourceId',
        'Address1Type' => 'REST v2 Address has no type label',
        'Address2Type' => 'REST v2 Address has no type label',
        'Address3Type' => 'REST v2 Address has no type label',
        'ContactNotes' => 'listed in the fields parameter but not a property of the Contact or CreateUpdateContactRequest schema',
    ];

    /** Contact properties requested explicitly (the default response may omit some). */
    private const REST_FIELDS = 'addresses,anniversary_date,birth_date,company,contact_type,create_time,email_addresses,family_name,'
        . 'fax_numbers,given_name,id,job_title,leadsource_id,middle_name,owner_id,phone_numbers,preferred_locale,preferred_name,'
        . 'prefix,referral_code,spouse_name,suffix,tag_ids,time_zone,update_time,website,account_id,assistant_name,assistant_phone,'
        . 'billing_information,created_by,last_updated_by';

    public function name(): string
    {
        return 'Contact';
    }

    public function unmapped(): array
    {
        return self::NO_EQUIVALENT;
    }

    public function scanIsIdOrdered(): bool
    {
        return true; // listContacts / listOrders are walked as id keysets (order_by id asc)
    }

    public function load(int $id): ?array
    {
        $contact = $this->ctx->find('/rest/v2/contacts/' . $id, ['fields' => self::REST_FIELDS]);
        return $contact === null ? null : self::toLegacy($contact);
    }

    public function scan(array $queryData): iterable
    {
        $filter = Pushdown::join([
            isset($queryData['Email']) ? Pushdown::clause('email', $queryData['Email'], prefix: true) : null,
            isset($queryData['FirstName']) ? Pushdown::clause('given_name', $queryData['FirstName'], prefix: true) : null,
            isset($queryData['LastName']) ? Pushdown::clause('family_name', $queryData['LastName'], prefix: true) : null,
            isset($queryData['MiddleName']) ? Pushdown::clause('middle_name', $queryData['MiddleName'], prefix: true) : null,
            isset($queryData['Website']) ? Pushdown::clause('website', $queryData['Website'], prefix: true) : null,
            isset($queryData['City']) ? Pushdown::clause('city', $queryData['City'], prefix: true) : null,
            isset($queryData['CompanyID']) ? Pushdown::clause('company_id', $queryData['CompanyID']) : null,
            isset($queryData['Id']) ? Pushdown::clause('contact_id', $queryData['Id'], ordered: true) : null,
        ]);
        $query = ['fields' => self::REST_FIELDS];
        if ($filter !== null) {
            $query['filter'] = $filter;
        }
        foreach ($this->ctx->each('listContacts', '/rest/v2/contacts', $query) as $contact) {
            yield self::toLegacy($contact);
        }
    }

    public function create(array $values): int
    {
        $this->checkWritable($values);
        $body = $this->toRest($values, []);
        $created = $this->ctx->rest->post('/rest/v2/contacts', $body);
        return (int) Value::id($created['id'] ?? null);
    }

    /**
     * ContactService.addWithDupCheck -> createContact?duplicate_option=... (same three strategies).
     *
     * @param array<string, mixed> $values
     */
    public function createWithDuplicateCheck(array $values, string $checkType): int
    {
        if (!in_array($checkType, ['Email', 'EmailAndName', 'EmailAndNameAndCompany'], true)) {
            throw ShimFault::invalidParameter('Invalid dupCheckType ' . $checkType);
        }
        $this->checkWritable($values);
        $created = $this->ctx->rest->post('/rest/v2/contacts', $this->toRest($values, []), ['duplicate_option' => $checkType]);
        return (int) Value::id($created['id'] ?? null);
    }

    public function update(int $id, array $values): int
    {
        $this->checkWritable($values);
        if ($values === []) {
            return $id;
        }
        $touchesLists = array_intersect_key($values, self::EMAILS + self::PHONES + self::FAXES + self::ADDRESSES) !== [];
        $current = [];
        if ($touchesLists) {
            $current = $this->ctx->find('/rest/v2/contacts/' . $id, ['fields' => 'id,email_addresses,phone_numbers,fax_numbers,addresses']);
            if ($current === null) {
                throw ShimFault::recordNotFound('Contact', $id);
            }
        }
        $body = $this->toRest($values, $current);
        try {
            $this->ctx->rest->patch('/rest/v2/contacts/' . $id, $body, ['update_mask' => implode(',', array_keys($body))]);
        } catch (\KeapExit\Rest\KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('Contact', $id, $e) : $e;
        }
        return $id;
    }

    public function delete(int $id): bool
    {
        try {
            $this->ctx->rest->delete('/rest/v2/contacts/' . $id);
        } catch (\KeapExit\Rest\KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('Contact', $id, $e) : $e;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function checkWritable(array $values): void
    {
        $this->checkFields($values);
        $this->rejectFields($values, self::NO_EQUIVALENT);
        foreach (array_keys(self::READ_ONLY) as $field) {
            if (array_key_exists($field, $values)) {
                $hint = match ($field) {
                    'Groups' => 'use ContactService.addToGroup/removeFromGroup',
                    'Company' => 'REST v2 links a company by id; set CompanyID',
                    default => 'read-only in REST v2',
                };
                throw ShimFault::noRestEquivalent('Contact', $field, $hint);
            }
        }
    }

    /**
     * Legacy write struct -> REST body. List properties are rebuilt from $current (slot by slot).
     *
     * @param array<string, mixed> $values
     * @param array<mixed> $current
     * @return array<string, mixed>
     */
    public function toRest(array $values, array $current): array
    {
        $body = [];
        foreach ($values as $field => $value) {
            if (isset(self::SCALARS[$field])) {
                $body[self::SCALARS[$field]] = Value::string($value);
            } elseif (isset(self::IDS[$field])) {
                $body[self::IDS[$field]] = Value::isEmpty($value) ? null : Value::restId($value, $field);
            } elseif (isset(self::DATES[$field])) {
                $body[self::DATES[$field]] = Value::isEmpty($value) ? null : Value::dateOnly($value, $field);
            } elseif ($field === 'CompanyID') {
                $body['company'] = Value::isEmpty($value) ? null : ['id' => Value::restId($value, 'CompanyID')];
            }
        }
        foreach (self::listMaps() as $property => [$map, $required]) {
            $touched = array_intersect_key($values, $map);
            if ($touched === []) {
                continue;
            }
            // countries first, so State can become an ISO region_code once the country is known
            uksort($touched, static fn (string $a, string $b): int => [!str_starts_with($a, 'Country'), $a] <=> [!str_starts_with($b, 'Country'), $b]);
            /** @var array<string, array<string, mixed>> $slots */
            $slots = [];
            foreach (is_array($current[$property] ?? null) ? $current[$property] : [] as $entry) {
                if (is_array($entry) && is_string($entry['field'] ?? null)) {
                    $slots[$entry['field']] = self::writableEntry($property, $entry);
                }
            }
            foreach ($touched as $field => $value) {
                [$slot, $prop] = $map[$field];
                $slots[$slot] ??= ['field' => $slot];
                if ($property === 'addresses' && ($prop === 'region' || $prop === 'country')) {
                    $this->addressCode($slots[$slot], $prop, Value::string($value), $field);
                    continue;
                }
                $slots[$slot][$prop] = Value::string($value);
            }
            $entries = [];
            foreach ($slots as $slot => $entry) {
                $content = array_filter(array_diff_key($entry, ['field' => 1]), static fn (mixed $v): bool => !Value::isEmpty($v));
                if ($content === [] || ($required !== null && !isset($content[$required]))) {
                    continue; // clearing Email/Phone1 (or every part of an address) removes the slot
                }
                $entries[$slot] = ['field' => $slot] + $content;
            }
            ksort($entries);
            $body[$property] = array_values($entries);
        }
        return $body;
    }

    /**
     * REST list property => [legacy field => [slot, entry property], property an entry cannot lack].
     *
     * @return array<string, array{array<string, array{string, string}>, string|null}>
     */
    private static function listMaps(): array
    {
        $emails = [];
        foreach (self::EMAILS as $legacy => $slot) {
            $emails[$legacy] = [$slot, 'email'];
        }
        return [
            'email_addresses' => [$emails, 'email'],
            'phone_numbers' => [self::PHONES, 'number'],
            'fax_numbers' => [self::FAXES, 'number'],
            'addresses' => [self::ADDRESSES, null],
        ];
    }

    /**
     * REST v2 wants ISO codes on writes (Address.country/region are deprecated long names).
     *
     * @param array<string, mixed> $entry
     */
    private function addressCode(array &$entry, string $prop, string $value, string $field): void
    {
        $value = trim($value);
        if ($prop === 'country') {
            unset($entry['country'], $entry['country_code']);
            if ($value === '') {
                return;
            }
            if (preg_match('/^[A-Z]{3}$/', $value) === 1) {
                $entry['country_code'] = $value;
                return;
            }
            $entry['country'] = $value;
            $this->ctx->warn($field . ' "' . $value . '" sent as deprecated Address.country; REST v2 expects an ISO 3166-1 alpha-3 country_code (e.g. USA) on writes');
            return;
        }
        unset($entry['region'], $entry['region_code']);
        if ($value === '') {
            return;
        }
        if (preg_match('/^[A-Z]{2}-[A-Z0-9]{1,3}$/', $value) === 1) {
            $entry['region_code'] = $value;
            return;
        }
        $country = $entry['country_code'] ?? null;
        if ($country === 'USA' && preg_match('/^[A-Z]{2}$/', $value) === 1) {
            $entry['region_code'] = 'US-' . $value;
            return;
        }
        $entry['region'] = $value;
        $this->ctx->warn($field . ' "' . $value . '" sent as deprecated Address.region; REST v2 expects an ISO 3166-2 region_code (e.g. US-AZ) on writes');
    }

    /**
     * A list entry from a GET, reduced to what a write may carry.
     *
     * @param array<mixed> $entry
     * @return array<string, mixed>
     */
    private static function writableEntry(string $property, array $entry): array
    {
        $allowed = match ($property) {
            'email_addresses' => ['email', 'field'],
            'phone_numbers' => ['number', 'extension', 'type', 'field'],
            'fax_numbers' => ['number', 'type', 'field'],
            default => ['line1', 'line2', 'locality', 'region', 'region_code', 'postal_code', 'zip_code', 'zip_four', 'country', 'country_code', 'field'],
        };
        /** @var array<string, mixed> $kept */
        $kept = array_intersect_key($entry, array_flip($allowed));
        if (isset($kept['region_code'])) {
            unset($kept['region']);
        }
        if (isset($kept['country_code'])) {
            unset($kept['country']);
        }
        return $kept;
    }

    /**
     * REST Contact -> legacy row (every mapped field, empty ones left out).
     *
     * @param array<mixed> $c
     * @return array<string, mixed>
     */
    public static function toLegacy(array $c): array
    {
        $row = ['Id' => Value::id($c['id'] ?? null)];
        foreach (self::SCALARS as $legacy => $rest) {
            $row[$legacy] = is_scalar($c[$rest] ?? null) ? (string) $c[$rest] : null;
        }
        foreach (self::IDS as $legacy => $rest) {
            $row[$legacy] = Value::id($c[$rest] ?? null);
        }
        foreach (self::DATES as $legacy => $rest) {
            $row[$legacy] = Value::date($c[$rest] ?? null);
        }
        $row['DateCreated'] = Value::date($c['create_time'] ?? null);
        $row['LastUpdated'] = Value::date($c['update_time'] ?? null);
        $row['CreatedBy'] = Value::id($c['created_by'] ?? null);
        $row['LastUpdatedBy'] = Value::id($c['last_updated_by'] ?? null);
        $row['AccountId'] = Value::id($c['account_id'] ?? null);
        $company = is_array($c['company'] ?? null) ? $c['company'] : [];
        $row['CompanyID'] = Value::id($company['id'] ?? null);
        $row['Company'] = is_string($company['company_name'] ?? null) ? $company['company_name'] : null;
        $tags = array_values(array_filter(array_map([Value::class, 'id'], is_array($c['tag_ids'] ?? null) ? $c['tag_ids'] : [])));
        sort($tags);
        $row['Groups'] = $tags === [] ? null : implode(',', $tags);

        $bySlot = static function (mixed $list): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $entry) {
                if (is_array($entry) && is_string($entry['field'] ?? null)) {
                    $out[$entry['field']] = $entry;
                }
            }
            return $out;
        };
        $emails = $bySlot($c['email_addresses'] ?? null);
        foreach (self::EMAILS as $legacy => $slot) {
            $row[$legacy] = is_string($emails[$slot]['email'] ?? null) ? $emails[$slot]['email'] : null;
        }
        foreach ([[self::PHONES, $bySlot($c['phone_numbers'] ?? null)], [self::FAXES, $bySlot($c['fax_numbers'] ?? null)]] as [$map, $slots]) {
            foreach ($map as $legacy => [$slot, $prop]) {
                $row[$legacy] = is_scalar($slots[$slot][$prop] ?? null) ? (string) $slots[$slot][$prop] : null;
            }
        }
        $addresses = $bySlot($c['addresses'] ?? null);
        foreach (self::ADDRESSES as $legacy => [$slot, $prop]) {
            $a = $addresses[$slot] ?? [];
            $value = match ($prop) {
                // a US state written as "AZ" goes out as region_code "US-AZ" and comes back as "AZ"
                'region' => $a['region'] ?? (is_string($a['region_code'] ?? null) && ($a['country_code'] ?? null) === 'USA' && str_starts_with($a['region_code'], 'US-')
                    ? substr($a['region_code'], 3) : $a['region_code'] ?? null),
                'country' => $a['country'] ?? $a['country_code'] ?? null,
                'postal_code' => $a['postal_code'] ?? $a['zip_code'] ?? null,
                default => $a[$prop] ?? null,
            };
            $row[$legacy] = is_scalar($value) ? (string) $value : null;
        }
        return $row;
    }
}
