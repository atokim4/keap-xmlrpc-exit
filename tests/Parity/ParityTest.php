<?php

declare(strict_types=1);

namespace KeapExit\Tests\Parity;

use KeapExit\Tests\Stub\StubServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Legacy infusionsoft/php-sdk over XML-RPC vs the shim over REST v2, same code, same inputs.
 * resources/parity.json is the published record of this suite (scripts/run-parity.php).
 */
final class ParityTest extends TestCase
{
    private static StubServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = StubServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    /**
     * @return iterable<string, array{Scenario}>
     */
    public static function scenarios(): iterable
    {
        foreach (Scenarios::all() as $scenario) {
            yield $scenario->name => [$scenario];
        }
    }

    #[DataProvider('scenarios')]
    public function testScenarioHasParity(Scenario $scenario): void
    {
        $row = (new ParityRunner(self::$server))->run($scenario);
        self::assertSame([], $row['stub_errors']);
        if ($scenario->kind === 'fault') {
            self::assertIsArray($row['legacy']);
            self::assertArrayHasKey('__fault', $row['legacy'], 'baseline must fault');
        } else {
            self::assertFalse(is_array($row['legacy']) && isset($row['legacy']['__fault']), 'baseline must succeed: ' . json_encode($row['legacy']));
        }
        self::assertSame($row['legacy'], $row['shim'], 'legacy (left) vs shim (right)');
        self::assertSame('parity', $row['status']);
    }

    public function testPublishedParityRecordIsCurrent(): void
    {
        $file = dirname(__DIR__, 2) . '/resources/parity.json';
        self::assertFileExists($file, 'run php scripts/run-parity.php');
        $published = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($published);
        $names = array_map(static fn (Scenario $s): string => $s->name, Scenarios::all());
        self::assertSame($names, array_column($published['scenarios'], 'name'), 'parity.json is stale: rerun scripts/run-parity.php');
        self::assertSame(count($names), $published['summary']['parity']);
    }
}
