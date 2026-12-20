<?php

declare(strict_types=1);

namespace KeapExit\XmlRpc;

/** An XML-RPC <fault>, e.g. Keap's "[InvalidKey]Invalid Key" or "[RecordNotFound]...". */
final class Fault extends \RuntimeException
{
    public function __construct(public readonly int $faultCode, public readonly string $faultString)
    {
        parent::__construct($faultString, $faultCode);
    }
}
