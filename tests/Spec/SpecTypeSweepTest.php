<?php

declare(strict_types=1);

namespace KeapExit\Tests\Spec;

use PHPUnit\Framework\TestCase;

/** Pins the R15 numbers to the committed spec copy; a spec refresh must re-check them. */
final class SpecTypeSweepTest extends TestCase
{
    public function testExampleTypeConflictsMatchRecordedFinding(): void
    {
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/check-spec-types.php'));
        $result = json_decode((string) $out, true);
        self::assertIsArray($result);
        self::assertSame(1536, $result['typed_with_example']);
        self::assertSame(309, $result['conflicting']);
        self::assertSame(['string <- int' => 301, 'string <- float' => 8], $result['by_pair']);
        self::assertSame(['total' => 91, 'string' => 87], $result['id_properties']);
    }
}
