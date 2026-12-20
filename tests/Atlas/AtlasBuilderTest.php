<?php

declare(strict_types=1);

namespace KeapExit\Tests\Atlas;

use KeapExit\Atlas\AtlasBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AtlasBuilderTest extends TestCase
{
    /** @var array{methods: list<array<string, mixed>>, tables: list<array<string, mixed>>, summary: array<string, int>, errors: list<string>} */
    private static array $atlas;

    public static function setUpBeforeClass(): void
    {
        self::$atlas = AtlasBuilder::fromResources()->build();
    }

    public function testEveryJudgmentResolvesAgainstTheOfficialSpec(): void
    {
        self::assertSame([], self::$atlas['errors']);
    }

    public function testEveryCatalogMethodIsCovered(): void
    {
        $catalog = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/xmlrpc-catalog.json'), true);
        self::assertIsArray($catalog);
        self::assertCount(count($catalog['methods']), self::$atlas['methods']);
        self::assertSame(count($catalog['methods']), array_sum(self::$atlas['summary']));
    }

    public function testCommittedAtlasIsRegeneratedFromSources(): void
    {
        $committed = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/atlas.json'), true);
        self::assertIsArray($committed);
        $parity = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/parity.json'), true);
        self::assertIsArray($parity);
        $published = AtlasBuilder::fromResources()->buildPublished($parity);
        self::assertSame($published['summary'], $committed['summary'], 'run php scripts/build-atlas.php');
        self::assertSame($published['methods'], $committed['methods']);
        self::assertSame($published['tables'], $committed['tables']);
    }

    public function testParityVerdictNeedsEveryScenarioOfAMethodToPass(): void
    {
        $methods = [['method' => 'A.a'], ['method' => 'B.b'], ['method' => 'C.c']];
        $marked = AtlasBuilder::withParity($methods, ['methods' => ['A.a' => ['scenarios' => 2, 'parity' => 2], 'B.b' => ['scenarios' => 3, 'parity' => 2]]]);
        self::assertSame(['parity', 'spec-read', 'spec-read'], array_column($marked, 'verified'));
        self::assertSame([2, 3, 0], array_column($marked, 'parity_scenarios'));
    }

    public function testEveryMappedRowCarriesSpecLineAndLegacySource(): void
    {
        foreach (self::$atlas['methods'] as $row) {
            self::assertNotSame([], $row['legacy_sources'], $row['method']);
            foreach ($row['rest'] as $op) {
                self::assertGreaterThan(0, $op['spec_line'], $row['method'] . ' ' . $op['operationId']);
                self::assertStringStartsWith('/rest/v2/', $op['path']);
            }
        }
        foreach (self::$atlas['tables'] as $row) {
            self::assertMatchesRegularExpression('/Generated\/\w+\.php:\d+$/', $row['legacy_source'], $row['table']);
        }
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function anchorRows(): iterable
    {
        yield 'groups are tags' => ['ContactService.addToGroup', 'exact', ['applyTags']];
        yield 'opt-in' => ['APIEmailService.optIn', 'exact', ['updateEmailAddressOptStatus']];
        yield 'placeOrder fans out' => ['OrderService.placeOrder', 'multi-call', ['createOrder', 'createOrderItem', 'applyTax', 'createPaymentForAnOrder']];
        yield 'action sets gone' => ['ContactService.runActionSequence', 'none', []];
        yield 'contact custom field update gap' => ['DataService.updateCustomField', 'partial', ['updateOrderCustomField', 'updateSubscriptionCustomField']];
    }

    /**
     * @param list<string> $ops
     */
    #[DataProvider('anchorRows')]
    public function testAnchorRows(string $method, string $status, array $ops): void
    {
        $row = null;
        foreach (self::$atlas['methods'] as $candidate) {
            if ($candidate['method'] === $method) {
                $row = $candidate;
            }
        }
        self::assertNotNull($row);
        self::assertSame($status, $row['status']);
        self::assertSame($ops, array_column($row['rest'], 'operationId'));
    }

    public function testInvalidJudgmentsAreReported(): void
    {
        $catalog = ['methods' => [
            ['method' => 'A.one', 'aliases' => [['source' => 'x.php:1']]],
            ['method' => 'A.two', 'aliases' => [['source' => 'x.php:2']]],
            ['method' => 'A.three', 'aliases' => [['source' => 'x.php:3']]],
        ]];
        $ops = ['operations' => [['operationId' => 'realOp', 'method' => 'GET', 'path' => '/rest/v2/x', 'spec_line' => 9]]];
        $map = ['methods' => [
            'A.one' => ['status' => 'exact', 'ops' => ['madeUpOp']],
            'A.two' => ['status' => 'none', 'ops' => ['realOp']],
            'A.ghost' => ['status' => 'none', 'ops' => []],
        ], 'tables' => ['NoSuchTable' => ['status' => 'exact', 'list' => 'realOp']]];
        $errors = (new AtlasBuilder($catalog, $ops, ['tables' => []], $map))->build()['errors'];
        self::assertContains('A.one: operationId madeUpOp is not in the official spec', $errors);
        self::assertContains('A.two: status none must not list operations', $errors);
        self::assertContains('no judgment for catalog method A.three', $errors);
        self::assertContains('judgment for unknown method A.ghost', $errors);
        self::assertContains('unknown legacy table NoSuchTable', $errors);
    }

    public function testCsvHasOneLinePerMethodAndCitesSwaggerLines(): void
    {
        $csv = AtlasBuilder::toCsv(self::$atlas['methods']);
        $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", trim($csv))));
        self::assertCount(count(self::$atlas['methods']) + 1, $rows);
        self::assertSame(['xmlrpc_method', 'status', 'rest_v2', 'spec_lines', 'note', 'legacy_sources', 'verified'], $rows[0]);
        self::assertStringContainsString('swagger.yml:', implode("\n", array_column($rows, 3)));
    }
}
