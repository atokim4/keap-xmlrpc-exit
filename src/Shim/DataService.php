<?php

declare(strict_types=1);

namespace KeapExit\Shim;

use KeapExit\Shim\Table\Table;

/**
 * Same public API as infusionsoft/php-sdk's Infusionsoft\Api\DataService (XML-RPC), served from REST v2.
 */
final class DataService
{
    public function __construct(private readonly Context $ctx, private readonly TableRegistry $tables)
    {
    }

    /**
     * @param array<string, mixed> $values
     */
    public function add(string $table, array $values): int
    {
        return $this->tables->get($table)->create($values);
    }

    /**
     * @param list<string> $wantedFields
     * @return array<string, mixed>
     */
    public function load(string $table, int|string $recordId, array $wantedFields): array
    {
        $adapter = $this->tables->get($table);
        $this->checkReadable($adapter, $wantedFields);
        $row = $adapter->load($this->id($recordId, 'recordId'));
        if ($row === null) {
            throw ShimFault::recordNotFound($table, $recordId);
        }
        return LegacyQuery::project($row, $wantedFields);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(string $table, int|string $Id, array $values): int
    {
        return $this->tables->get($table)->update($this->id($Id, 'Id'), $values);
    }

    public function delete(string $table, int|string $Id): bool
    {
        return $this->tables->get($table)->delete($this->id($Id, 'Id'));
    }

    /**
     * @param list<string> $returnFields
     * @return list<array<string, mixed>>
     */
    public function findByField(string $table, int $limit, int $page, string $fieldName, mixed $fieldValue, array $returnFields): array
    {
        return $this->query($table, $limit, $page, [$fieldName => $fieldValue], $returnFields, 'Id', true);
    }

    /**
     * @param array<string, mixed> $queryData
     * @param list<string> $selectedFields
     * @return list<array<string, mixed>>
     */
    public function query(string $table, int $limit, int $page, array $queryData, array $selectedFields, ?string $orderBy = null, bool $ascending = true): array
    {
        LegacyQuery::checkPaging($limit, $page);
        $adapter = $this->tables->get($table);
        if ($orderBy === null || $orderBy === '') {
            // ContactGroupAssign has no Id: keep the listing order there
            $orderBy = in_array('Id', $adapter->fields(), true) ? 'Id' : null;
        }
        $this->checkReadable($adapter, [...$selectedFields, ...array_map('strval', array_keys($queryData)), ...($orderBy === null ? [] : [$orderBy])]);
        // Id ascending over an id-ordered listing: stop once the requested page is complete
        $stopAfter = $orderBy === 'Id' && $ascending && $adapter->scanIsIdOrdered() ? ($page + 1) * $limit : null;
        $rows = $this->matching($adapter, $queryData, $stopAfter);
        if ($orderBy !== null) {
            $rows = LegacyQuery::sort($rows, $orderBy, $ascending);
        }
        $slice = array_slice($rows, $page * $limit, $limit);
        return array_map(static fn (array $row): array => LegacyQuery::project($row, $selectedFields), $slice);
    }

    /**
     * @param array<string, mixed> $queryData
     */
    public function count(string $table, array $queryData): int
    {
        $adapter = $this->tables->get($table);
        $this->checkReadable($adapter, array_map('strval', array_keys($queryData)));
        return count($this->matching($adapter, $queryData));
    }

    public function getAppSetting(string $module, string $setting): never
    {
        throw AtlasNotes::unsupported('DataService.getAppSetting');
    }

    public function authenticateUser(string $username, string $passwordHash): never
    {
        throw AtlasNotes::unsupported('DataService.authenticateUser');
    }

    public function getTemporaryKey(string $username, string $passwordHash): never
    {
        throw AtlasNotes::unsupported('DataService.getTemporaryKey');
    }

    public function getUserInfo(): never
    {
        throw AtlasNotes::unsupported('DataService.getUserInfo');
    }

    public function addCustomField(string $customFieldType, string $displayName, string $dataType, int $headerId): never
    {
        throw AtlasNotes::unsupported('DataService.addCustomField');
    }

    public function updateCustomField(int $customFieldId, mixed $values): never
    {
        throw AtlasNotes::unsupported('DataService.updateCustomField');
    }

    public function getAppointmentCal(int $appointmentId): never
    {
        throw AtlasNotes::unsupported('DataService.getAppointmentCal');
    }

    /**
     * @param array<string, mixed> $queryData
     * @return list<array<string, mixed>>
     */
    private function matching(Table $adapter, array $queryData, ?int $stopAfter = null): array
    {
        $rows = [];
        $scanned = 0;
        foreach ($adapter->scan($queryData) as $row) {
            if (++$scanned > $this->ctx->maxScan) {
                throw ShimFault::queryTooBroad($adapter->name(), $this->ctx->maxScan);
            }
            if (LegacyQuery::matches($row, $queryData)) {
                $rows[] = $row;
                if ($stopAfter !== null && count($rows) >= $stopAfter) {
                    break;
                }
            }
        }
        return $rows;
    }

    /**
     * @param list<string> $fields
     */
    private function checkReadable(Table $adapter, array $fields): void
    {
        $unmapped = $adapter->unmapped();
        foreach ($fields as $field) {
            if (str_starts_with($field, '_')) {
                throw ShimFault::notMapped($adapter->name(), 'custom field ' . $field . ' (REST v2 custom_fields by id)');
            }
            if (!in_array($field, $adapter->fields(), true)) {
                throw ShimFault::noFieldFound($adapter->name(), $field);
            }
            if (isset($unmapped[$field])) {
                throw ShimFault::noRestEquivalent($adapter->name(), $field, $unmapped[$field]);
            }
        }
    }

    private function id(int|string $id, string $what): int
    {
        return (int) Value::restId($id, $what);
    }
}
