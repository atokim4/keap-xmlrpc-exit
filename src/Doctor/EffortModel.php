<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * Planning estimate, not a quote. Hours per distinct method(+table), by atlas verdict:
 *
 *   shim      0.25  exact/partial method the KeapExit shim already runs with parity tests: swap the client, re-test
 *   exact     0.5   one REST v2 call with the same meaning
 *   multi-call 1.5  several REST v2 calls stitched together
 *   partial   2     REST v2 drops fields or behaviour: decide what to do about the gap
 *   unknown   2     name not in the catalog: read the code first
 *   none      4     no REST v2 equivalent: redesign the feature
 *
 * plus 0.15 h per extra call site of the same method, 1 h to move a legacy API key to a Service Account Key /
 * OAuth (0.5 h otherwise), and 20% for a regression pass. Range = 0.75x .. 1.5x, rounded to half hours.
 */
final class EffortModel
{
    /** Tables the shim's DataService implements (src/Shim/TableRegistry.php; pinned by DoctorTest). */
    public const SHIM_TABLES = ['Contact', 'ContactGroup', 'ContactGroupAssign', 'Product', 'Job', 'Invoice', 'Payment'];

    private const HOURS = ['shim' => 0.25, 'exact' => 0.5, 'multi-call' => 1.5, 'partial' => 2.0, 'unknown' => 2.0, 'none' => 4.0];

    private const PER_EXTRA_SITE = 0.15;

    /** @param array{status: string, verified: string, ops: list<string>, note: string} $verdict */
    public static function bucket(array $verdict, ?string $table): string
    {
        if ($verdict['verified'] === 'parity' && ($table === null || in_array($table, self::SHIM_TABLES, true))) {
            return 'shim';
        }
        return array_key_exists($verdict['status'], self::HOURS) ? $verdict['status'] : 'none';
    }

    public static function action(string $bucket): string
    {
        return match ($bucket) {
            'shim' => 'swap client to the shim, re-test',
            'exact' => 'one REST v2 call',
            'multi-call' => 'several REST v2 calls',
            'partial' => 'REST v2 loses fields/behaviour: review',
            'unknown' => 'not in catalog: read the code',
            default => 'no REST v2 equivalent: redesign',
        };
    }

    /**
     * @param list<array{bucket: string, sites: int}> $groups
     * @return array{hours: float, low: float, high: float, auth_hours: float}
     */
    public static function estimate(array $groups, bool $legacyApiKey): array
    {
        $hours = 0.0;
        foreach ($groups as $group) {
            $hours += self::HOURS[$group['bucket']] + self::PER_EXTRA_SITE * max(0, $group['sites'] - 1);
        }
        if ($groups === []) {
            return ['hours' => 0.0, 'low' => 0.0, 'high' => 0.0, 'auth_hours' => 0.0];
        }
        $auth = $legacyApiKey ? 1.0 : 0.5;
        $total = ($hours + $auth) * 1.2;
        return [
            'hours' => self::half($total),
            'low' => self::half($total * 0.75),
            'high' => self::half($total * 1.5),
            'auth_hours' => $auth,
        ];
    }

    private static function half(float $h): float
    {
        return max(0.5, round($h * 2) / 2);
    }
}
