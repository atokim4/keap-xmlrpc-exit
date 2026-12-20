<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * One XML-RPC call site.
 *
 * $via says how the call was recognised:
 *  - raw:      a "Service.method" string literal (hand-rolled XML-RPC, xmlrpc.inc, IXR, Zend/Laminas, $infusionsoft->request())
 *  - php-sdk:  infusionsoft/php-sdk service chain or variable, e.g. $infusionsoft->data()->query(...)
 *  - isdk:     PHP-iSDK method on an iSDK object, e.g. $app->dsQuery(...)
 *  - novak:    novaksolutions/infusionsoft-php-sdk static call, e.g. Infusionsoft_DataService::query(...)
 *  - novak-object: novaksolutions table object, e.g. new Infusionsoft_Contact($id) (DataService load/add/update)
 *  - bundled:  a wrapper method of an XML-RPC client copied into the project, learned from that copy
 *              (e.g. an iSDK fork's getWebTrackingServiceTag() that sends WebTrackingService.getWebTrackingScriptTag)
 */
final class Finding
{
    public const VIA = ['raw', 'php-sdk', 'isdk', 'novak', 'novak-object', 'bundled'];

    public function __construct(
        public readonly string $file,
        public readonly int $line,
        public readonly string $method,
        public readonly ?string $table,
        public readonly string $via,
        public readonly string $snippet,
        public readonly bool $inTests = false,
    ) {
    }

    public function service(): string
    {
        return explode('.', $this->method)[0];
    }

    /** Key used to group call sites for the effort estimate. */
    public function key(): string
    {
        return $this->method . ($this->table !== null ? '(' . $this->table . ')' : '');
    }
}
