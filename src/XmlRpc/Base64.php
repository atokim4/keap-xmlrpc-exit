<?php

declare(strict_types=1);

namespace KeapExit\XmlRpc;

/** Marks a binary string that must travel as <base64> (FileService payloads). */
final class Base64
{
    public function __construct(public readonly string $bytes)
    {
    }
}
