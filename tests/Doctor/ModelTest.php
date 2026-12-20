<?php

declare(strict_types=1);

namespace KeapExit\Tests\Doctor;

use KeapExit\Doctor\EffortModel;
use KeapExit\Doctor\MethodIndex;
use KeapExit\Shim\Infusionsoft;
use KeapExit\Tests\Support\ScriptedTransport;

final class ModelTest extends DoctorTestCase
{
    public function testCatalogLookups(): void
    {
        $i = self::index();
        self::assertSame('DataService.query', $i->isdkMethod('dsQuery'));
        self::assertSame('ContactService.addToGroup', $i->isdkMethod('GRPASSIGN'));
        self::assertNull($i->isdkMethod('save'));
        self::assertSame('ContactService.add', $i->phpSdkMethod('ContactService', 'add'));
        self::assertSame('APIEmailService.optIn', $i->phpSdkMethod('APIEmailService', 'optIn'));
        self::assertNull($i->phpSdkMethod('DataService', 'nope'));
        self::assertTrue($i->isService('DataService'));
        self::assertFalse($i->isService('EmailService'));
        self::assertSame('ContactGroupAssign', $i->table('contactgroupassign'));
        self::assertNull($i->table('Infusionsoft'));
    }

    public function testEveryPhpSdkAccessorServiceHasCatalogMethods(): void
    {
        $catalog = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/xmlrpc-catalog.json'), true);
        self::assertIsArray($catalog);
        $classes = [];
        foreach ($catalog['methods'] as $m) {
            foreach ($m['aliases'] as $a) {
                if ($a['client'] === 'infusionsoft/php-sdk') {
                    $classes[explode('::', $a['call'])[0]] = true;
                }
            }
        }
        foreach (MethodIndex::PHP_SDK_ACCESSORS as $accessor => [$class]) {
            self::assertArrayHasKey($class, $classes, "{$accessor}() -> {$class} has no catalog aliases");
        }
    }

    public function testPhpSdkAccessorsMatchTheLegacySdk(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/vendor/infusionsoft/php-sdk/src/Infusionsoft/Infusionsoft.php');
        foreach (MethodIndex::PHP_SDK_ACCESSORS as $accessor => [$class, $needsXml]) {
            self::assertMatchesRegularExpression('/public function ' . $accessor . '\((\$api = \'rest\')?\)/', $src);
            self::assertStringContainsString("getApi('{$class}')", $src);
            $signature = $needsXml ? "public function {$accessor}(\$api = 'rest')" : "public function {$accessor}()";
            self::assertStringContainsString($signature, $src, $accessor);
        }
    }

    public function testNovakMapping(): void
    {
        $i = self::index();
        self::assertSame(['DataService.query', null], $i->novakMethod('DataService', 'queryWithOrderBy'));
        self::assertSame(['APIEmailService.optOut', null], $i->novakMethod('EmailService', 'optOut'));
        self::assertSame(['DataService.query', 'DataFormField'], $i->novakMethod('CustomFieldService', 'getCachedCustomFields'));
        self::assertSame(['DataService.echo', null], $i->novakMethod('DataService', 'ping'));
        self::assertSame(['ContactService.weird', null], $i->novakMethod('ContactService', 'weird'), 'real service, unknown method -> unknown verdict');
        self::assertNull($i->novakMethod('AffiliateDataService', 'sortCommissions'));
        self::assertNull($i->novakMethod('MadeUpService', 'x'));
    }

    public function testVerdictTakesTheWorseOfMethodAndTable(): void
    {
        $i = self::index();
        self::assertSame('partial', $i->verdict('DataService.query', 'Contact')['status']);
        self::assertSame('parity', $i->verdict('DataService.query', 'Contact')['verified']);
        $cg = $i->verdict('DataService.query', 'ContactGroup');
        self::assertSame('partial', $cg['status'], 'query is partial even on an exact table');
        $none = $i->verdict('DataService.query', 'CCharge');
        self::assertSame('none', $none['status'], 'CCharge has no REST v2 resource in the atlas');
        self::assertSame('spec-read', $none['verified']);
        self::assertStringContainsString('CCharge', $none['note']);
        self::assertSame('unknown', $i->verdict('ContactService.nope', null)['status']);
        self::assertSame('exact', $i->verdict('ContactService.addToGroup', null)['status']);
    }

    public function testRankOrder(): void
    {
        $ranked = ['none', 'exact', 'partial', 'unknown', 'multi-call'];
        usort($ranked, static fn (string $a, string $b): int => MethodIndex::rank($a) <=> MethodIndex::rank($b));
        self::assertSame(['exact', 'multi-call', 'partial', 'unknown', 'none'], $ranked);
    }

    public function testShimTablesMatchTheShim(): void
    {
        $shim = Infusionsoft::withToken('doctor-test-token', 'http://127.0.0.1:1', new ScriptedTransport([]));
        $registry = (new \ReflectionProperty(Infusionsoft::class, 'tables'))->getValue($shim);
        self::assertInstanceOf(\KeapExit\Shim\TableRegistry::class, $registry);
        $supported = $registry->supported();
        sort($supported);
        $declared = EffortModel::SHIM_TABLES;
        sort($declared);
        self::assertSame($supported, $declared);
    }

    public function testBuckets(): void
    {
        $parity = ['status' => 'partial', 'verified' => 'parity', 'ops' => [], 'note' => ''];
        self::assertSame('shim', EffortModel::bucket($parity, null));
        self::assertSame('shim', EffortModel::bucket($parity, 'Contact'));
        self::assertSame('partial', EffortModel::bucket($parity, 'Lead'), 'shim does not implement Lead');
        self::assertSame('exact', EffortModel::bucket(['status' => 'exact', 'verified' => 'spec-read', 'ops' => [], 'note' => ''], null));
        self::assertSame('none', EffortModel::bucket(['status' => 'weird', 'verified' => '', 'ops' => [], 'note' => ''], null));
        foreach (['shim', 'exact', 'multi-call', 'partial', 'unknown', 'none'] as $b) {
            self::assertNotSame('', EffortModel::action($b));
        }
    }

    public function testEstimateArithmetic(): void
    {
        self::assertSame(['hours' => 0.0, 'low' => 0.0, 'high' => 0.0, 'auth_hours' => 0.0], EffortModel::estimate([], true));
        // (0.25 + 4 + 0.15*2 + 1 auth) * 1.2 = 6.66 -> 6.5 ; low 4.995 -> 5 ; high 9.99 -> 10
        $e = EffortModel::estimate([['bucket' => 'shim', 'sites' => 1], ['bucket' => 'none', 'sites' => 3]], true);
        self::assertSame(['hours' => 6.5, 'low' => 5.0, 'high' => 10.0, 'auth_hours' => 1.0], $e);
        // (0.5 + 0.5) * 1.2 = 1.2 -> 1.0 ; low 0.9 -> 1.0 ; high 1.8 -> 2.0
        $small = EffortModel::estimate([['bucket' => 'exact', 'sites' => 1]], false);
        self::assertSame(['hours' => 1.0, 'low' => 1.0, 'high' => 2.0, 'auth_hours' => 0.5], $small);
    }

    public function testReportGroupsAndCounts(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$c->query('ContactService.addToGroup', 1);\n\$c->query('ContactService.runActionSequence', 1);\n\$c->query('ContactService.addToGroup', 2);\n\$c->query('DataService.query', \$k, 'Contact');\n\$c->query('ContactService.nope');\n"]);
        $groups = $r->groups();
        self::assertSame(['ContactService.runActionSequence', 'ContactService.nope', 'DataService.query(Contact)', 'ContactService.addToGroup'], array_column($groups, 'key'));
        self::assertSame(2, $groups[3]['sites']);
        self::assertSame(['a.php:2', 'a.php:4'], $groups[3]['files']);
        self::assertSame('shim', $groups[3]['bucket']);
        self::assertSame(['exact' => 1, 'multi-call' => 0, 'partial' => 1, 'none' => 1, 'unknown' => 1], $r->statusCounts());
        self::assertSame(['ContactService', 'DataService'], $r->services());
        $effort = $r->effort();
        // (0.25+0.15 + 4 + 2 + 0.25 + 0.5 auth) * 1.2 = 8.58 -> 8.5
        self::assertSame(8.5, $effort['hours']);
    }

    public function testReportArrayShape(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$app = new iSDK; \$app->cfgCon('a');\n\$app->dsLoad('Contact', 1, ['Id']);\n"]);
        $a = $r->toArray();
        self::assertSame('keap-doctor', $a['tool']);
        self::assertSame('xmlrpc', $a['verdict']);
        self::assertSame(1, $a['call_sites']);
        self::assertSame(['api_key'], $a['auth']);
        self::assertSame('DataService.load', $a['findings'][0]['method']);
        self::assertSame('Contact', $a['findings'][0]['table']);
        self::assertSame(['getContact'], $a['methods'][0]['ops']);
    }
}
