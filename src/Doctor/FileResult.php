<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * What one PHP file contributes. Candidates only become findings when the project proves the client they need
 * (an iSDK method name like optIn() means nothing unless the project ships or instantiates iSDK).
 */
final class FileResult
{
    /**
     * @param 'app'|'sdk' $role  sdk = the file defines an XML-RPC client (iSDK, xmlrpc.inc, novaksolutions, infusionsoft/php-sdk)
     * @param list<Finding> $findings  call sites that need no further evidence
     * @param list<array{0: Finding, 1: string}> $candidates  [finding, required evidence key]
     * @param array<string, true> $evidence  'isdk' / 'php-sdk' proven by this file
     * @param list<array{kind: string, line: int, snippet: string}> $auth
     * @param list<int> $endpoints  lines naming a Keap XML-RPC endpoint URL
     * @param array<string, string> $wrapperAliases  sdk files only: wrapper function => XML-RPC method it sends
     */
    public function __construct(
        public readonly string $file,
        public readonly string $role,
        public readonly ?string $sdkReason,
        public readonly array $findings,
        public readonly array $candidates,
        public readonly array $evidence,
        public readonly array $auth,
        public readonly array $endpoints = [],
        public readonly array $wrapperAliases = [],
    ) {
    }
}
