<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\Context;
use KeapExit\Shim\ShimFault;

abstract class AbstractTable implements Table
{
    /** @var array<string, list<string>>|null */
    private static ?array $legacyFields = null;

    public function __construct(protected readonly Context $ctx)
    {
    }

    public function fields(): array
    {
        if (self::$legacyFields === null) {
            $raw = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/xmlrpc-tables.json');
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::$legacyFields = [];
            foreach (is_array($decoded) && is_array($decoded['tables'] ?? null) ? $decoded['tables'] : [] as $table => $def) {
                if (is_string($table) && is_array($def) && is_array($def['fields'] ?? null)) {
                    self::$legacyFields[$table] = array_values(array_filter($def['fields'], 'is_string'));
                }
            }
        }
        return self::$legacyFields[$this->name()] ?? [];
    }

    public function unmapped(): array
    {
        return [];
    }

    public function scanIsIdOrdered(): bool
    {
        return false;
    }

    public function create(array $values): int
    {
        throw ShimFault::notMapped($this->name(), 'DataService.add');
    }

    public function update(int $id, array $values): int
    {
        throw ShimFault::notMapped($this->name(), 'DataService.update');
    }

    public function delete(int $id): bool
    {
        throw ShimFault::notMapped($this->name(), 'DataService.delete');
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function checkFields(array $values): void
    {
        foreach (array_keys($values) as $field) {
            if (!in_array((string) $field, $this->fields(), true)) {
                throw ShimFault::noFieldFound($this->name(), (string) $field);
            }
        }
    }

    /**
     * Fields that a write may not carry.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $rejected legacy field => reason
     */
    protected function rejectFields(array $values, array $rejected): void
    {
        foreach ($rejected as $field => $why) {
            if (array_key_exists($field, $values)) {
                throw ShimFault::noRestEquivalent($this->name(), $field, $why);
            }
        }
    }
}
