<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use KeapExit\XmlRpc\Codec;
use KeapExit\XmlRpc\Fault;

/**
 * Baseline XML-RPC endpoint (POST /crm/xmlrpc/v1) for the parity harness.
 *
 * It keeps its own legacy-shaped tables (Contact, ContactGroup, Job, Invoice, Payment, Product,
 * RecurringOrder...) with field names from resources/xmlrpc-tables.json. It never shares storage or field
 * mapping with the REST stub, so a parity row only passes when the shim's translation really matches.
 *
 * Legacy conventions modelled (sources in the atlas): first param is the API key; DataService.query
 * pages are 0-based with limit <= 1000, '%' is a wildcard, '~null~' matches empty, '~<~' '~<=~' '~>~'
 * '~>=~' '~<>~' prefix comparisons; empty fields are omitted from returned structs; dates are
 * dateTime.iso8601; APIEmailService.optIn does not override an opt-out (PHP-iSDK src/isdk.php:991).
 */
final class XmlRpcStub
{
    private const MAX_LIMIT = 1000;
    private const CLOCK_START = 1796083200;
    private const DATE_FIELD = '/(^Date|Date$|DateCreated|LastUpdated|Birthday|Anniversary|PayDate|DueDate)/';
    private const NUMERIC = '/(^Id$|Id$|ID$|Amt$|Price$|Total$|Paid$|Due$|^Qty$|Status$|^Weight$|^Taxable$|^Shippable$|^Frequency$|^AutoCharge$)/';

    /** @var array<string, array{fields: list<string>, source: string}> */
    private array $tables;

    private StubState $state;

    public function __construct(private readonly string $stateFile, ?string $tablesFile = null)
    {
        $tablesFile ??= dirname(__DIR__, 2) . '/resources/xmlrpc-tables.json';
        $decoded = json_decode((string) file_get_contents($tablesFile), true, 512, JSON_THROW_ON_ERROR);
        /** @var array{tables: array<string, array{fields: list<string>, source: string}>} $decoded */
        $this->tables = $decoded['tables'];
    }

    /**
     * @param array<string, string> $headers lower-case names
     */
    public function handle(string $body, array $headers): StubResponse
    {
        $codec = new Codec();
        try {
            [$method, $params] = $codec->decodeCall($body);
        } catch (\Throwable $e) {
            return new StubResponse(200, $codec->encodeFault(-1, 'Malformed request: ' . $e->getMessage()), ['Content-Type' => 'text/xml']);
        }
        $hasHeaderKey = ($headers['x-keap-api-key'] ?? '') !== '' || str_starts_with($headers['authorization'] ?? '', 'Bearer ');
        return StubState::transaction($this->stateFile, function (StubState $state) use ($codec, $method, $params, $hasHeaderKey): StubResponse {
            $this->state = $state;
            try {
                $key = array_shift($params);
                if (!$hasHeaderKey && (!is_string($key) || $key === '')) {
                    throw new Fault(2, '[InvalidKey]Invalid Key');
                }
                $result = $this->dispatch($method, $params);
                $state->record(['api' => 'xmlrpc', 'method' => $method, 'ok' => true]);
                return new StubResponse(200, $codec->encodeResponse($result), ['Content-Type' => 'text/xml']);
            } catch (Fault $f) {
                $state->record(['api' => 'xmlrpc', 'method' => $method, 'ok' => false, 'fault' => $f->getMessage()]);
                return new StubResponse(200, $codec->encodeFault($f->faultCode, $f->getMessage()), ['Content-Type' => 'text/xml']);
            }
        });
    }

    /**
     * @return list<string>
     */
    public static function implementedMethods(): array
    {
        return [
            'ContactService.add', 'ContactService.addWithDupCheck', 'ContactService.update', 'ContactService.load', 'ContactService.merge',
            'ContactService.addToGroup', 'ContactService.removeFromGroup', 'ContactService.findByEmail',
            'DataService.add', 'DataService.update', 'DataService.load', 'DataService.delete', 'DataService.query',
            'DataService.count', 'DataService.findByField',
            'APIEmailService.optIn', 'APIEmailService.optOut', 'APIEmailService.getOptStatus',
        ];
    }

    /**
     * @param list<mixed> $p
     */
    private function dispatch(string $method, array $p): mixed
    {
        return match ($method) {
            'ContactService.add' => $this->add('Contact', $this->struct($p, 0)),
            'ContactService.addWithDupCheck' => $this->addWithDupCheck($this->struct($p, 0), $this->str($p, 1)),
            'ContactService.update' => $this->update('Contact', $this->int($p, 0), $this->struct($p, 1)),
            'ContactService.load' => $this->load('Contact', $this->int($p, 0), $this->fields($p, 1)),
            'ContactService.merge' => $this->merge($this->int($p, 0), $this->int($p, 1)),
            'ContactService.addToGroup' => $this->addToGroup($this->int($p, 0), $this->int($p, 1)),
            'ContactService.removeFromGroup' => $this->removeFromGroup($this->int($p, 0), $this->int($p, 1)),
            'ContactService.findByEmail' => $this->query('Contact', self::MAX_LIMIT, 0, ['Email' => $this->str($p, 0)], $this->fields($p, 1), 'Id', true),
            'DataService.add' => $this->add($this->str($p, 0), $this->struct($p, 1)),
            'DataService.update' => $this->update($this->str($p, 0), $this->int($p, 1), $this->struct($p, 2)),
            'DataService.load' => $this->load($this->str($p, 0), $this->int($p, 1), $this->fields($p, 2)),
            'DataService.delete' => $this->delete($this->str($p, 0), $this->int($p, 1)),
            'DataService.query' => $this->query($this->str($p, 0), $this->int($p, 1), $this->int($p, 2), $this->struct($p, 3), $this->fields($p, 4), isset($p[5]) ? $this->str($p, 5) : null, (bool) ($p[6] ?? true)),
            'DataService.count' => count($this->matching($this->str($p, 0), $this->struct($p, 1))),
            'DataService.findByField' => $this->query($this->str($p, 0), $this->int($p, 1), $this->int($p, 2), [$this->str($p, 3) => $p[4] ?? ''], $this->fields($p, 5), 'Id', true),
            'APIEmailService.optIn' => $this->opt($this->str($p, 0), true),
            'APIEmailService.optOut' => $this->opt($this->str($p, 0), false),
            'APIEmailService.getOptStatus' => $this->optStatus($this->str($p, 0)),
            default => throw new Fault(-1, 'No such handler: ' . $method),
        };
    }

    // ---------------------------------------------------------------- parameter helpers

    /** @param list<mixed> $p @return array<string, mixed> */
    private function struct(array $p, int $i): array
    {
        $v = $p[$i] ?? null;
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            throw new Fault(3, '[InvalidParameter]Expected struct at parameter ' . ($i + 2));
        }
        /** @var array<string, mixed> $v */
        return $v;
    }

    /** @param list<mixed> $p */
    private function int(array $p, int $i): int
    {
        $v = $p[$i] ?? null;
        if (is_int($v) || (is_string($v) && preg_match('/^\d+$/', $v) === 1)) {
            return (int) $v;
        }
        throw new Fault(3, '[InvalidParameter]Expected int at parameter ' . ($i + 2));
    }

    /** @param list<mixed> $p */
    private function str(array $p, int $i): string
    {
        $v = $p[$i] ?? null;
        if (!is_string($v) && !is_int($v)) {
            throw new Fault(3, '[InvalidParameter]Expected string at parameter ' . ($i + 2));
        }
        return (string) $v;
    }

    /** @param list<mixed> $p @return list<string> */
    private function fields(array $p, int $i): array
    {
        $v = $p[$i] ?? null;
        if (!is_array($v) || !array_is_list($v)) {
            throw new Fault(3, '[InvalidParameter]Expected array of field names at parameter ' . ($i + 2));
        }
        return array_map(static fn (mixed $f): string => (string) (is_scalar($f) ? $f : ''), $v);
    }

    private function checkTable(string $table): void
    {
        if (!isset($this->tables[$table])) {
            throw new Fault(3, '[InvalidParameter]Invalid table name: ' . $table);
        }
    }

    private function checkField(string $table, string $field): void
    {
        if (!in_array($field, $this->tables[$table]['fields'], true) && !str_starts_with($field, '_')) {
            throw new Fault(3, '[NoFieldFound]No field found: ' . $table . '.' . $field);
        }
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s', self::CLOCK_START + $this->state->nextId('clock', 0));
    }

    private function tableKey(string $table): string
    {
        return 'xmlrpc.' . $table;
    }

    /**
     * Normalise a value the way the legacy API stores it.
     */
    private function store(string $field, mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function render(string $table, array $row, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $this->checkField($table, $field);
            $value = $row[$field] ?? null;
            if ($value === null || $value === '') {
                continue; // the legacy API omits empty fields
            }
            if (is_string($value) && preg_match(self::DATE_FIELD, $field) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
                $value = new \DateTimeImmutable(substr($value, 0, 19), new \DateTimeZone('UTC'));
            } elseif (is_string($value) && preg_match(self::NUMERIC, $field) === 1 && is_numeric($value)) {
                $value = str_contains($value, '.') ? (float) $value : (int) $value;
            }
            $out[$field] = $value;
        }
        return $out;
    }

    // ---------------------------------------------------------------- data operations

    /**
     * @param array<string, mixed> $values
     */
    private function add(string $table, array $values): int
    {
        $this->checkTable($table);
        $id = $this->state->nextId($this->tableKey($table));
        $row = ['Id' => $id];
        foreach ($values as $field => $value) {
            $this->checkField($table, (string) $field);
            if ($field !== 'Id') {
                $row[$field] = $this->store((string) $field, $value);
            }
        }
        $now = $this->now();
        if (in_array('DateCreated', $this->tables[$table]['fields'], true)) {
            $row['DateCreated'] ??= $now;
        }
        if (in_array('LastUpdated', $this->tables[$table]['fields'], true)) {
            $row['LastUpdated'] = $now;
        }
        $this->state->put($this->tableKey($table), (string) $id, $row);
        return $id;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(string $table, int $id, array $values): int
    {
        $this->checkTable($table);
        $row = $this->state->row($this->tableKey($table), (string) $id);
        if ($row === null) {
            throw new Fault(4, '[RecordNotFound]Record was not found');
        }
        foreach ($values as $field => $value) {
            $this->checkField($table, (string) $field);
            if ($field !== 'Id') {
                $row[$field] = $this->store((string) $field, $value);
            }
        }
        if (in_array('LastUpdated', $this->tables[$table]['fields'], true)) {
            $row['LastUpdated'] = $this->now();
        }
        $this->state->put($this->tableKey($table), (string) $id, $row);
        return $id;
    }

    /**
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function load(string $table, int $id, array $fields): array
    {
        $this->checkTable($table);
        $row = $this->state->row($this->tableKey($table), (string) $id);
        if ($row === null) {
            throw new Fault(4, '[RecordNotFound]Record was not found');
        }
        return $this->render($table, $row, $fields);
    }

    private function delete(string $table, int $id): bool
    {
        $this->checkTable($table);
        if ($this->state->row($this->tableKey($table), (string) $id) === null) {
            throw new Fault(4, '[RecordNotFound]Record was not found');
        }
        $this->state->remove($this->tableKey($table), (string) $id);
        return true;
    }

    /**
     * @param array<string, mixed> $queryData
     * @return list<array<string, mixed>>
     */
    private function matching(string $table, array $queryData): array
    {
        $this->checkTable($table);
        foreach (array_keys($queryData) as $field) {
            $this->checkField($table, (string) $field);
        }
        $rows = $table === 'ContactGroupAssign' ? $this->groupAssignRows() : array_values($this->state->table($this->tableKey($table)));
        return array_values(array_filter($rows, fn (array $row): bool => $this->rowMatches($row, $queryData)));
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $queryData
     */
    private function rowMatches(array $row, array $queryData): bool
    {
        foreach ($queryData as $field => $wanted) {
            $actual = $row[$field] ?? null;
            $actual = $actual === null ? '' : (string) (is_scalar($actual) ? $actual : '');
            if ($wanted instanceof \DateTimeInterface) {
                $wanted = $wanted->format('Y-m-d H:i:s');
            }
            $wanted = is_bool($wanted) ? ($wanted ? '1' : '0') : (string) (is_scalar($wanted) ? $wanted : '');
            if ($wanted === '~null~') {
                if ($actual !== '') {
                    return false;
                }
                continue;
            }
            if (preg_match('/^~(<>|<=|>=|<|>)~\s*(.*)$/s', $wanted, $m) === 1) {
                if ($actual === '' && $m[1] !== '<>') {
                    return false;
                }
                $cmp = is_numeric($actual) && is_numeric($m[2]) ? (float) $actual <=> (float) $m[2] : strcmp($actual, $m[2]);
                $ok = match ($m[1]) { '<>' => $cmp !== 0, '<=' => $cmp <= 0, '>=' => $cmp >= 0, '<' => $cmp < 0, default => $cmp > 0 };
                if (!$ok) {
                    return false;
                }
                continue;
            }
            $pattern = '/^' . str_replace('%', '.*', preg_quote($wanted, '/')) . '$/is';
            if (preg_match($pattern, $actual) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $queryData
     * @param list<string> $fields
     * @return list<array<string, mixed>>
     */
    private function query(string $table, int $limit, int $page, array $queryData, array $fields, ?string $orderBy, bool $ascending): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new Fault(3, '[InvalidParameter]Limit must be between 1 and 1000');
        }
        if ($page < 0) {
            throw new Fault(3, '[InvalidParameter]Page must be >= 0');
        }
        $rows = $this->matching($table, $queryData);
        $orderBy = $orderBy === null || $orderBy === '' ? 'Id' : $orderBy;
        $this->checkField($table, $orderBy);
        usort($rows, static function (array $a, array $b) use ($orderBy): int {
            $x = $a[$orderBy] ?? '';
            $y = $b[$orderBy] ?? '';
            $c = is_numeric($x) && is_numeric($y) ? (float) $x <=> (float) $y : strcmp((string) (is_scalar($x) ? $x : ''), (string) (is_scalar($y) ? $y : ''));
            return $c !== 0 ? $c : ((int) ($a['Id'] ?? 0) <=> (int) ($b['Id'] ?? 0));
        });
        if (!$ascending) {
            $rows = array_reverse($rows);
        }
        $slice = array_slice($rows, $page * $limit, $limit);
        return array_map(fn (array $row): array => $this->render($table, $row, $fields), $slice);
    }

    // ---------------------------------------------------------------- contact services

    /**
     * @param array<string, mixed> $data
     */
    private function addWithDupCheck(array $data, string $type): int
    {
        if (!in_array($type, ['Email', 'EmailAndName', 'EmailAndNameAndCompany'], true)) {
            throw new Fault(3, '[InvalidParameter]Invalid dupCheckType ' . $type);
        }
        $email = (string) ($data['Email'] ?? '');
        if ($email !== '') {
            foreach ($this->state->table($this->tableKey('Contact')) as $row) {
                $same = strcasecmp((string) ($row['Email'] ?? ''), $email) === 0;
                if ($same && $type !== 'Email') {
                    $same = strcasecmp((string) ($row['FirstName'] ?? ''), (string) ($data['FirstName'] ?? '')) === 0
                        && strcasecmp((string) ($row['LastName'] ?? ''), (string) ($data['LastName'] ?? '')) === 0;
                }
                if ($same && $type === 'EmailAndNameAndCompany') {
                    $same = strcasecmp((string) ($row['Company'] ?? ''), (string) ($data['Company'] ?? '')) === 0;
                }
                if ($same) {
                    return $this->update('Contact', (int) $row['Id'], $data);
                }
            }
        }
        return $this->add('Contact', $data);
    }

    private function merge(int $keepId, int $dropId): bool
    {
        $keep = $this->state->row($this->tableKey('Contact'), (string) $keepId);
        $drop = $this->state->row($this->tableKey('Contact'), (string) $dropId);
        if ($keep === null || $drop === null || $keepId === $dropId) {
            throw new Fault(4, '[RecordNotFound]Record was not found');
        }
        foreach ($drop as $field => $value) {
            if (($keep[$field] ?? '') === '' || ($keep[$field] ?? null) === null) {
                $keep[$field] = $value;
            }
        }
        $keep['Id'] = $keepId;
        $groups = array_unique(array_filter(array_merge(explode(',', (string) ($keep['Groups'] ?? '')), explode(',', (string) ($drop['Groups'] ?? '')))));
        sort($groups);
        $keep['Groups'] = implode(',', $groups);
        $this->state->put($this->tableKey('Contact'), (string) $keepId, $keep);
        $this->state->remove($this->tableKey('Contact'), (string) $dropId);
        foreach ($this->state->table('xmlrpc.groupApplied') as $key => $when) {
            if (str_starts_with($key, $dropId . ':')) {
                $this->state->remove('xmlrpc.groupApplied', $key);
                $this->state->put('xmlrpc.groupApplied', $keepId . substr($key, strlen((string) $dropId)), $when);
            }
        }
        return true;
    }

    private function addToGroup(int $contactId, int $groupId): bool
    {
        $contact = $this->state->row($this->tableKey('Contact'), (string) $contactId);
        if ($contact === null || $this->state->row($this->tableKey('ContactGroup'), (string) $groupId) === null) {
            throw new Fault(4, '[RecordNotFound]Record was not found');
        }
        $groups = array_filter(explode(',', (string) ($contact['Groups'] ?? '')));
        if (!in_array((string) $groupId, $groups, true)) {
            $groups[] = (string) $groupId;
            $this->state->put('xmlrpc.groupApplied', $contactId . ':' . $groupId, ['at' => $this->now()]);
        }
        sort($groups);
        $contact['Groups'] = implode(',', $groups);
        $this->state->put($this->tableKey('Contact'), (string) $contactId, $contact);
        return true;
    }

    private function removeFromGroup(int $contactId, int $groupId): bool
    {
        $contact = $this->state->row($this->tableKey('Contact'), (string) $contactId);
        if ($contact === null) {
            throw new Fault(4, '[RecordNotFound]Record was not found');
        }
        $groups = array_values(array_filter(explode(',', (string) ($contact['Groups'] ?? '')), static fn (string $g): bool => $g !== '' && $g !== (string) $groupId));
        $contact['Groups'] = implode(',', $groups);
        $this->state->put($this->tableKey('Contact'), (string) $contactId, $contact);
        $this->state->remove('xmlrpc.groupApplied', $contactId . ':' . $groupId);
        return true;
    }

    /**
     * ContactGroupAssign is a view over Contact.Groups.
     *
     * @return list<array<string, mixed>>
     */
    private function groupAssignRows(): array
    {
        $rows = [];
        foreach ($this->state->table($this->tableKey('Contact')) as $contact) {
            foreach (array_filter(explode(',', (string) ($contact['Groups'] ?? ''))) as $groupId) {
                $group = $this->state->row($this->tableKey('ContactGroup'), $groupId);
                $applied = $this->state->row('xmlrpc.groupApplied', $contact['Id'] . ':' . $groupId);
                $rows[] = ['ContactId' => (int) $contact['Id'], 'GroupId' => (int) $groupId, 'ContactGroup' => (string) ($group['GroupName'] ?? ''), 'DateCreated' => (string) ($applied['at'] ?? '')];
            }
        }
        return $rows;
    }

    // ---------------------------------------------------------------- email opt status

    private function opt(string $email, bool $in): bool
    {
        $key = strtolower($email);
        $row = $this->state->row('xmlrpc.optStatus', $key) ?? ['status' => 0, 'optedOut' => false];
        if ($in && ($row['optedOut'] ?? false) === true) {
            return false; // an explicit opt-out is not overridden by the API
        }
        $row = $in ? ['status' => 1, 'optedOut' => false] : ['status' => 0, 'optedOut' => true];
        $this->state->put('xmlrpc.optStatus', $key, $row);
        return true;
    }

    private function optStatus(string $email): int
    {
        $row = $this->state->row('xmlrpc.optStatus', strtolower($email));
        return (int) ($row['status'] ?? 0);
    }
}
