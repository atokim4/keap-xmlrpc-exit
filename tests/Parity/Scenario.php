<?php

declare(strict_types=1);

namespace KeapExit\Tests\Parity;

/**
 * One parity case: the same `run` closure is executed against the legacy SDK (XML-RPC stub) and
 * against the shim (REST v2 stub).
 *
 *  kind round-trip : both sides start empty and every write goes through the API under test
 *  kind read-seeded: each side is seeded natively (DataService.add on XML-RPC, REST order/payment
 *                    endpoints on REST v2) with the same business facts, then the same read runs
 *  kind fault      : both sides must fault with the same legacy fault code
 */
final class Scenario
{
    /**
     * @param list<string> $methods XML-RPC methods the case exercises
     * @param \Closure(object): mixed $run receives \Infusionsoft\Infusionsoft or KeapExit\Shim\Infusionsoft
     * @param (\Closure(\Infusionsoft\Infusionsoft): void)|null $seedLegacy
     * @param (\Closure(\KeapExit\Rest\RestClient, \KeapExit\Shim\Infusionsoft): void)|null $seedRest
     */
    public function __construct(
        public readonly string $name,
        public readonly string $kind,
        public readonly array $methods,
        public readonly \Closure $run,
        public readonly ?\Closure $seedLegacy = null,
        public readonly ?\Closure $seedRest = null,
    ) {
    }
}
