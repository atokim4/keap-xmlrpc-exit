<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * Everything keap-doctor knows about XML-RPC names, read from the published resources:
 *  - resources/xmlrpc-catalog.json: 126 XML-RPC methods with their infusionsoft/php-sdk and PHP-iSDK aliases
 *  - resources/atlas.json: REST v2 verdict per method and per legacy table
 *  - resources/xmlrpc-tables.json: legacy DataService table names
 */
final class MethodIndex
{
    /**
     * infusionsoft/php-sdk accessors that return an XML-RPC service, and whether they need the 'xml' argument
     * (vendor/infusionsoft/php-sdk/src/Infusionsoft/Infusionsoft.php, 1.6.8: contacts/emails/files/orders/products
     * default to REST v1 and only return the XML-RPC service for $api == 'xml').
     */
    public const PHP_SDK_ACCESSORS = [
        'affiliatePrograms' => ['AffiliateProgramService', false],
        'affiliates' => ['AffiliateService', false],
        'contacts' => ['ContactService', true],
        'data' => ['DataService', false],
        'discounts' => ['DiscountService', false],
        'creditcards' => ['CreditCardSubmissionService', false],
        'emails' => ['APIEmailService', true],
        'files' => ['FileService', true],
        'funnels' => ['FunnelService', false],
        'invoices' => ['InvoiceService', false],
        'orders' => ['OrderService', true],
        'products' => ['ProductService', true],
        'search' => ['SearchService', false],
        'shipping' => ['ShippingService', false],
        'webForms' => ['WebFormService', false],
        'webTracking' => ['WebTrackingService', false],
    ];

    /**
     * novaksolutions/infusionsoft-php-sdk helper classes and the XML-RPC service they call
     * (Infusionsoft/EmailService.php sends "APIEmailService.*"; the *DataService helpers extend Infusionsoft_DataService).
     */
    private const NOVAK_SERVICES = [
        'EmailService' => 'APIEmailService',
        'AffiliateDataService' => 'DataService',
        'ContactGroupAssignDataService' => 'DataService',
        'CustomFieldService' => 'DataService',
        'SavedSearchDataService' => 'DataService',
    ];

    /** novaksolutions method names that are not the XML-RPC name => [XML-RPC method, implied table]. */
    private const NOVAK_ALIASES = [
        'DataService.queryWithOrderBy' => ['DataService.query', null],
        'DataService.search' => ['DataService.query', null],
        'DataService.searchWithOrderBy' => ['DataService.query', null],
        'DataService.save' => ['DataService.add', null],
        'DataService.ping' => ['DataService.echo', null],
        'DataService.getAppointmentICal' => ['DataService.getAppointmentCal', null],
        'DataService.getUserData' => ['DataService.getUserInfo', null],
        'DataService.getMetaData' => ['DataService.query', 'DataFormField'],
        'DataService.getCustomFields' => ['DataService.query', 'DataFormField'],
        'DataService.getCachedCustomFields' => ['DataService.query', 'DataFormField'],
        'DataService.getCustomField' => ['DataService.query', 'DataFormField'],
    ];

    /** @var array<string, array{status: string, verified: string, ops: list<string>, note: string}> */
    private array $methods = [];

    /** @var array<string, string> php-sdk "Class::method" => XML-RPC method */
    private array $phpSdk = [];

    /** @var array<string, string> lowercased iSDK method => XML-RPC method */
    private array $isdk = [];

    /** @var array<string, string> lowercased table => canonical table name */
    private array $tableNames = [];

    /** @var array<string, string> table => atlas status */
    private array $tableStatus = [];

    /** @var array<string, array<string, string>> table => [list|get|create|update|delete => operationId] */
    private array $tableOps = [];

    /** DataService method => table REST role in atlas.json tables[].rest */
    private const DATA_ROLE = [
        'DataService.query' => 'list', 'DataService.findByField' => 'list', 'DataService.count' => 'list',
        'DataService.load' => 'get', 'DataService.add' => 'create', 'DataService.update' => 'update', 'DataService.delete' => 'delete',
    ];

    /** @var array<string, true> XML-RPC service names */
    private array $services = [];

    public function __construct(string $resourceDir)
    {
        $catalog = self::json($resourceDir . '/xmlrpc-catalog.json');
        foreach (self::listOf($catalog['methods'] ?? null) as $row) {
            $method = self::str($row['method'] ?? null);
            $this->services[explode('.', $method)[0]] = true;
            foreach (self::listOf($row['aliases'] ?? null) as $alias) {
                $call = self::str($alias['call'] ?? null);
                $client = self::str($alias['client'] ?? null);
                if ($client === 'isdk') {
                    $this->isdk[strtolower(substr($call, strlen('iSDK::')))] ??= $method;
                } elseif ($client === 'infusionsoft/php-sdk') {
                    $this->phpSdk[$call] = $method;
                }
            }
        }

        $atlas = self::json($resourceDir . '/atlas.json');
        foreach (self::listOf($atlas['methods'] ?? null) as $row) {
            $ops = [];
            foreach (self::listOf($row['rest'] ?? null) as $op) {
                $ops[] = self::str($op['operationId'] ?? null);
            }
            $this->methods[self::str($row['method'] ?? null)] = [
                'status' => self::str($row['status'] ?? null),
                'verified' => self::str($row['verified'] ?? null),
                'ops' => $ops,
                'note' => self::str($row['note'] ?? null),
            ];
        }
        foreach (self::listOf($atlas['tables'] ?? null) as $row) {
            $table = self::str($row['table'] ?? null);
            $this->tableStatus[$table] = self::str($row['status'] ?? null);
            foreach (is_array($row['rest'] ?? null) ? $row['rest'] : [] as $role => $op) {
                if (is_array($op) && is_string($op['operationId'] ?? null)) {
                    $this->tableOps[$table][(string) $role] = $op['operationId'];
                }
            }
        }

        $tables = self::json($resourceDir . '/xmlrpc-tables.json');
        $names = is_array($tables['tables'] ?? null) ? array_keys($tables['tables']) : [];
        foreach ([...$names, ...array_keys($this->tableStatus)] as $name) {
            $this->tableNames[strtolower((string) $name)] = (string) $name;
        }
    }

    public static function fromPackage(): self
    {
        return new self(dirname(__DIR__, 2) . '/resources');
    }

    public function isService(string $service): bool
    {
        return isset($this->services[$service]);
    }

    public function isMethod(string $method): bool
    {
        return isset($this->methods[$method]);
    }

    /** XML-RPC method for a php-sdk service class + method, e.g. ('ContactService', 'add'). */
    public function phpSdkMethod(string $class, string $name): ?string
    {
        return $this->phpSdk[$class . '::' . $name] ?? null;
    }

    public function isdkMethod(string $name): ?string
    {
        return $this->isdk[strtolower($name)] ?? null;
    }

    /**
     * XML-RPC method (and implied table) for a novaksolutions static call Infusionsoft_<Class>::<name>.
     * Null when the class is not an XML-RPC service, or is a helper and the method is local (e.g. sortCommissions).
     *
     * @return array{0: string, 1: ?string}|null
     */
    public function novakMethod(string $class, string $name): ?array
    {
        $service = self::NOVAK_SERVICES[$class] ?? $class;
        $method = $service . '.' . $name;
        if (isset(self::NOVAK_ALIASES[$method])) {
            return self::NOVAK_ALIASES[$method];
        }
        if (isset($this->methods[$method]) || (isset($this->services[$class]) && !isset(self::NOVAK_SERVICES[$class]))) {
            return [$method, null];
        }
        return null;
    }

    public function table(string $name): ?string
    {
        return $this->tableNames[strtolower($name)] ?? null;
    }

    /**
     * Atlas verdict for a call. DataService calls take the worse of the method and the table verdict.
     *
     * @return array{status: string, verified: string, ops: list<string>, note: string}
     */
    public function verdict(string $method, ?string $table): array
    {
        $row = $this->methods[$method] ?? ['status' => 'unknown', 'verified' => '', 'ops' => [], 'note' => 'Not in the method catalog (not an XML-RPC method of infusionsoft/php-sdk 1.6.8 or PHP-iSDK).'];
        if ($table !== null && isset(self::DATA_ROLE[$method], $this->tableOps[$table][self::DATA_ROLE[$method]])) {
            $row['ops'] = [$this->tableOps[$table][self::DATA_ROLE[$method]]];
        }
        if ($table !== null && str_starts_with($method, 'DataService.')) {
            $tableStatus = $this->tableStatus[$table] ?? 'none';
            if (self::rank($tableStatus) > self::rank($row['status'])) {
                $row['status'] = $tableStatus;
                $row['verified'] = 'spec-read';
                $row['note'] = isset($this->tableStatus[$table])
                    ? "Table {$table} is '{$tableStatus}' in the atlas."
                    : "Table {$table} has no REST v2 resource in the atlas.";
            }
        }
        return $row;
    }

    /** exact < multi-call < partial < unknown < none */
    public static function rank(string $status): int
    {
        return match ($status) {
            'exact' => 0,
            'multi-call' => 1,
            'partial' => 2,
            'unknown' => 3,
            default => 4,
        };
    }

    /** @return array<mixed> */
    private static function json(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<array<mixed>> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
