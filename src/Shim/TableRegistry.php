<?php

declare(strict_types=1);

namespace KeapExit\Shim;

use KeapExit\Shim\Table\ContactGroupAssignTable;
use KeapExit\Shim\Table\ContactGroupTable;
use KeapExit\Shim\Table\ContactTable;
use KeapExit\Shim\Table\InvoiceTable;
use KeapExit\Shim\Table\JobTable;
use KeapExit\Shim\Table\PaymentTable;
use KeapExit\Shim\Table\ProductTable;
use KeapExit\Shim\Table\Table;

final class TableRegistry
{
    /** @var array<string, Table> */
    private array $tables = [];

    private readonly ContactTable $contacts;

    /** @var list<string>|null */
    private ?array $legacyNames = null;

    public function __construct(Context $ctx)
    {
        $this->contacts = new ContactTable($ctx);
        foreach ([
            $this->contacts, new ContactGroupTable($ctx), new ContactGroupAssignTable($ctx), new ProductTable($ctx),
            new JobTable($ctx), new InvoiceTable($ctx), new PaymentTable($ctx),
        ] as $table) {
            $this->tables[$table->name()] = $table;
        }
    }

    public function contacts(): ContactTable
    {
        return $this->contacts;
    }

    public function get(string $name): Table
    {
        if (isset($this->tables[$name])) {
            return $this->tables[$name];
        }
        if (in_array($name, $this->legacyNames(), true)) {
            throw ShimFault::notMapped($name, 'DataService access to this table');
        }
        throw ShimFault::invalidParameter('Invalid table name: ' . $name);
    }

    /**
     * @return list<string>
     */
    public function supported(): array
    {
        return array_keys($this->tables);
    }

    /**
     * @return list<string>
     */
    private function legacyNames(): array
    {
        if ($this->legacyNames === null) {
            $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/xmlrpc-tables.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->legacyNames = is_array($decoded) && is_array($decoded['tables'] ?? null) ? array_map('strval', array_keys($decoded['tables'])) : [];
        }
        return $this->legacyNames;
    }
}
