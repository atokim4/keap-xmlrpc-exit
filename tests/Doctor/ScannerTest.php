<?php

declare(strict_types=1);

namespace KeapExit\Tests\Doctor;

final class ScannerTest extends DoctorTestCase
{
    private const ISDK_STUB = "<?php\nclass iSDK {\n  public function cfgCon(\$n, \$k = '') { return true; }\n  public function dsQuery(\$t, \$l, \$p, \$q, \$f) { return \$this->methodCaller('DataService.query', [\$t]); }\n}\n";

    public function testRawLiteralWithXmlrpcIncAndTable(): void
    {
        $r = $this->scan(['sync.php' => "<?php\n\$msg = new xmlrpcmsg('DataService.query', array(new xmlrpcval(\$key), new xmlrpcval('Contact'), new xmlrpcval(1000)));\n"]);
        self::assertSame(['DataService.query(Contact)'], self::keys($r));
        self::assertSame('raw', $r->findings[0]->via);
        self::assertSame(2, $r->findings[0]->line);
        self::assertSame('xmlrpc', $r->verdict());
    }

    public function testDoubleQuotedLiteralCounts(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$c->query(\"ContactService.addToGroup\", \$key, 12, 34);\n"]);
        self::assertSame(['ContactService.addToGroup'], self::keys($r));
    }

    public function testCommentedOutCallsAreIgnored(): void
    {
        $r = $this->scan(['a.php' => "<?php\n// \$app->dsQuery('Contact', 10, 0, [], []);\n/* \$c->query('ContactService.add', \$k, []); */\n/** @see DataService.query */\n"]);
        self::assertSame([], $r->findings);
        self::assertSame('none', $r->verdict());
    }

    public function testUnknownServiceStringIsNotACall(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$x = 'MailService.send';\n\$y = 'ContactService';\n\$z = 'contactservice.add';\n"]);
        self::assertSame([], $r->findings);
    }

    public function testKnownServiceUnknownMethodIsReportedAsUnknown(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$c->query('ContactService.doesNotExist', \$k);\n"]);
        self::assertSame(['ContactService.doesNotExist'], self::keys($r));
        self::assertSame('unknown', $r->groups()[0]['status']);
    }

    public function testIsdkCallsNeedIsdkEvidence(): void
    {
        $without = $this->scan(['a.php' => "<?php\n\$mailer->optIn(\$email, 'reason');\n\$x->dsQuery('Contact', 10, 0, [], []);\n"]);
        self::assertSame([], $without->findings, 'optIn()/dsQuery() on an unknown object is not XML-RPC evidence');

        $with = $this->scan([
            'lib/isdk.php' => self::ISDK_STUB,
            'a.php' => "<?php\n\$app = new iSDK;\n\$app->cfgCon('acme');\n\$app->optIn(\$email, 'reason');\n\$rows = \$app->dsQuery('Contact', 10, 0, ['Email' => '%'], ['Id']);\n",
        ]);
        self::assertSame(['APIEmailService.optIn', 'DataService.query(Contact)'], self::keys($with));
        self::assertSame(['isdk', 'isdk'], array_map(static fn ($f) => $f->via, $with->findings));
    }

    public function testIsdkEvidenceFromCfgConAlone(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$app->cfgCon('acme', 'key');\n\$app->grpAssign(\$id, 7);\n"]);
        self::assertSame(['ContactService.addToGroup'], self::keys($r));
    }

    public function testGenericIsdkNamesNeedProofInTheSameFile(): void
    {
        $r = $this->scan([
            'lib/isdk.php' => self::ISDK_STUB,
            'boot.php' => "<?php\n\$app = new iSDK; \$app->cfgCon('acme');\n",
            'mailchimp.php' => "<?php\n\$list->findByEmail(\$e);\n\$mailer->sendEmail(\$to);\n",
            'keap.php' => "<?php\n\$c = \$this->isdk->findByEmail(\$e, ['Id']);\n\$x = \$i2sdk->isdk->updateCon(\$id, []);\n",
        ]);
        self::assertSame(['ContactService.findByEmail', 'ContactService.update'], self::keys($r));
        self::assertSame('keap.php', $r->findings[0]->file);
    }

    public function testBuiltinClashNeedsAnIsdkReceiver(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$app = new iSDK();\ntry { \$app->getFile(12); } catch (Exception \$e) { log(\$e->getFile()); }\n\$sdk->replaceFile(1, 'x');\n"]);
        self::assertSame(['FileService.getFile', 'FileService.replaceFile'], self::keys($r));
        self::assertSame([3, 4], array_map(static fn ($f) => $f->line, $r->findings));
    }

    public function testIsdkMethodNamesAreCaseInsensitive(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$app = new iSDK();\n\$app->DSQUERY('Job', 1, 0, [], []);\n"]);
        self::assertSame(['DataService.query(Job)'], self::keys($r));
    }

    public function testPhpSdkChains(): void
    {
        $r = $this->scan(['a.php' => "<?php\nuse Infusionsoft\\Infusionsoft;\n\$is = new Infusionsoft([]);\n\$is->data()->query('Contact', 1000, 0, ['Id' => '%'], ['Id'], 'Id', true);\n\$is->contacts('xml')->add(['Email' => \$e]);\n\$is->contacts()->create(['email' => \$e]);\n\$is->invoices()->createBlankOrder(1, 'x', \$d, 0, 0);\n"]);
        self::assertSame(['DataService.query(Contact)', 'ContactService.add', 'InvoiceService.createBlankOrder'], self::keys($r));
        self::assertSame('php-sdk', $r->findings[0]->via);
    }

    public function testPhpSdkMagicPropertyXmlArgAndStaticFacade(): void
    {
        $r = $this->scan([
            'composer.json' => '{"require": {"infusionsoft/php-sdk": "^1.4"}}',
            'routes.php' => "<?php\n\$infusionsoft->data->query('Contact', 10, 0, ['FirstName' => 'John'], ['Id'], 'Id', true);\n\$infusionsoft->contacts->create([]);\n",
            'Ctl.php' => "<?php\nInfusionsoftFacade::data('xml')->query('Contact', 1, 0, ['Id' => '*'], ['Id'], 'Id', true);\n\$is->data('xml')->count('Job', []);\n",
        ]);
        self::assertSame(['DataService.query(Contact)', 'DataService.count(Job)', 'DataService.query(Contact)'], self::keys($r));
    }

    public function testHandBuiltMethodNameXml(): void
    {
        $r = $this->scan(['api.php' => "<?php\n\$path = \$this->url . 'crm/xmlrpc/v1?access_token=' . \$key;\n\$body = \"<?xml version='1.0'?><methodCall><methodName>DataService.\$service</methodName><params>\";\n\$tpl = '<methodCall><methodName>ContactService.addToGroup</methodName>';\n\$h = <<<XML\n<methodCall><methodName>InvoiceService.createBlankOrder</methodName>\nXML;\n"]);
        self::assertSame(['DataService.*', 'ContactService.addToGroup', 'InvoiceService.createBlankOrder'], self::keys($r));
        self::assertSame('unknown', $r->groups()[0]['status']);
        self::assertSame(['oauth'], $r->authKinds());
    }

    public function testPhpSdkRestV1AccessorWithoutXmlIsNotXmlRpc(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$is = new \\Infusionsoft\\Infusionsoft([]);\n\$is->contacts()->add(['Email' => 'a']);\n\$is->orders()->find(3);\n\$is->products('rest')->all();\n"]);
        self::assertSame([], $r->findings);
    }

    public function testPhpSdkVariableAndPropertyBindings(): void
    {
        $r = $this->scan(['a.php' => "<?php\nclass Sync {\n  public function __construct(private \\Infusionsoft\\Infusionsoft \$is) {}\n  public function run() {\n    \$data = \$this->is->data();\n    \$data->count('Contact', ['Email' => 'a%']);\n    \$this->emails = \$this->is->emails('xml');\n    \$this->emails->optOut('a@b.c', 'gdpr');\n  }\n}\n"]);
        self::assertSame(['DataService.count(Contact)', 'APIEmailService.optOut'], self::keys($r));
    }

    public function testPhpSdkNeedsEvidence(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$repo->data()->query('Contact', 10);\n"]);
        self::assertSame([], $r->findings, 'a generic ->data()->query() is not infusionsoft/php-sdk without proof');
    }

    public function testPhpSdkEvidenceFromComposerJson(): void
    {
        $r = $this->scan([
            'composer.json' => '{"require": {"infusionsoft/php-sdk": "^1.6"}}',
            'src/a.php' => "<?php\n\$this->client->data()->findByField('Contact', 10, 0, 'Email', \$e, ['Id']);\n",
        ]);
        self::assertSame(['DataService.findByField(Contact)'], self::keys($r));
        self::assertContains('php-sdk', $r->clients);
    }

    public function testPhpSdkUnknownMethodOnServiceIsSkipped(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$is = new \\Infusionsoft\\Infusionsoft([]);\n\$is->data()->somethingLocal();\n"]);
        self::assertSame([], $r->findings);
    }

    public function testNovakStaticCallsIncludingBaseClassAndAliases(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$id = Infusionsoft_ContactServiceBase::addWithDupCheck(\$data, 'Email');\n\$rows = Infusionsoft_DataService::queryWithOrderBy(new Infusionsoft_Contact(), ['Email' => \$e], 'Id');\nInfusionsoft_EmailService::optIn(\$e, 'x');\n\$fields = Infusionsoft_CustomFieldService::getCustomFields(new Infusionsoft_Contact());\nInfusionsoft_AffiliateDataService::sortCommissions(\$a, \$b);\n"]);
        self::assertSame([
            'ContactService.addWithDupCheck',
            'DataService.query(Contact)',
            'APIEmailService.optIn',
            'DataService.query(DataFormField)',
        ], self::keys($r));
        self::assertSame('novak', $r->findings[0]->via);
    }

    public function testNovakObjects(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$c = new Infusionsoft_Contact(\$id);\n\$n = new Infusionsoft_Contact();\n\$n->save();\n\$x = new Infusionsoft_Exception('no');\n"]);
        self::assertSame(['DataService.load(Contact)', 'DataService.add(Contact)'], self::keys($r));
        self::assertSame('novak-object', $r->findings[0]->via);
    }

    public function testNovakObjectInsideStaticCallArgsIsNotCountedTwice(): void
    {
        $r = $this->scan(['a.php' => "<?php\nInfusionsoft_DataService::count(new Infusionsoft_Job(), ['Id' => '%']);\n"]);
        self::assertSame(['DataService.count(Job)'], self::keys($r));
    }

    public function testSdkFilesAreNotCallSites(): void
    {
        $r = $this->scan([
            'isdk/isdk.php' => self::ISDK_STUB,
            'isdk/xmlrpc.inc' => "<?php\nclass xmlrpc_client { function send(\$m) { return new xmlrpcresp(); } }\n\$m = new xmlrpcmsg('ContactService.add');\n",
            'novak/Infusionsoft/ContactServiceBase.php' => "<?php\nclass Infusionsoft_ContactServiceBase extends Infusionsoft_Service { public static function add(\$d) { return parent::send(null, 'ContactService.add', [\$d]); } }\n",
            'novak/Infusionsoft/Contact.php' => "<?php\nclass Infusionsoft_Contact extends Infusionsoft_Generated_Contact { function x() { return new Infusionsoft_Contact(1); } }\n",
            'php-sdk/Api/DataService.php' => "<?php\nnamespace Infusionsoft\\Api;\nclass DataService { function query() { return \$this->client->request('DataService.query'); } }\n",
        ]);
        self::assertSame([], $r->findings);
        self::assertSame('sdk-only', $r->verdict());
        self::assertCount(5, $r->sdkFiles);
        $reasons = array_column($r->sdkFiles, 'reason');
        self::assertContains('class iSDK', $reasons);
        self::assertContains('namespace Infusionsoft\\Api', $reasons);
        self::assertContains('class Infusionsoft_Contact', $reasons);
    }

    public function testOwnClassesWithInfusionsoftPrefixAreAppCode(): void
    {
        $r = $this->scan(['plugin.php' => "<?php\nclass Infusionsoft_Gravity_Forms_Feed { function go(\$c) { return \$c->query('ContactService.add', \$this->key, []); } }\n"]);
        self::assertSame(['ContactService.add'], self::keys($r));
    }

    public function testWrapperAliasesLearnedFromBundledClient(): void
    {
        $r = $this->scan([
            'isdk.php' => "<?php\nclass iSDK {\n  public function getWebTrackingServiceTag() { \$c = [\$this->key]; return \$this->methodCaller('WebTrackingService.getWebTrackingScriptTag', \$c); }\n  public function twoCalls() { \$this->methodCaller('ContactService.add', []); return \$this->methodCaller('ContactService.update', []); }\n}\n",
            'admin.php' => "<?php\n\$myApp = new iSDK;\n\$tag = \$myApp->getWebTrackingServiceTag();\n\$myApp->twoCalls();\n",
        ]);
        self::assertSame(['WebTrackingService.getWebTrackingScriptTag'], self::keys($r), 'only single-call wrappers are learned');
        self::assertSame('bundled', $r->findings[0]->via);
    }

    public function testOnlyIsdkCopiesTeachAliases(): void
    {
        $r = $this->scan([
            'lib/Api/ContactService.php' => "<?php\nnamespace Infusionsoft\\Api;\nclass ContactService { public function load(\$id) { return \$this->client->request('ContactService.load', \$id); } }\n",
            'lib/isdk.php' => self::ISDK_STUB,
            'app.php' => "<?php\n\$app = new iSDK;\n\$view->load('home');\n",
        ]);
        self::assertSame([], $r->findings, 'php-sdk class methods like load() are not learned');
    }

    public function testLearnedAliasesNeedABundledClient(): void
    {
        $r = $this->scan(['admin.php' => "<?php\n\$x->getWebTrackingServiceTag();\n"]);
        self::assertSame([], $r->findings);
    }

    public function testDynamicEndpointVerdict(): void
    {
        $r = $this->scan(['infusionsoft.php' => "<?php\nclass Api { function __call(\$name, \$args) {\n  \$method = ucfirst(\$name) . 'Service' . '.' . array_shift(\$args);\n  \$client = new WP_HTTP_IXR_Client('https://' . \$this->sub . '.infusionsoft.com/api/xmlrpc');\n  return call_user_func_array([\$client, 'query'], array_merge([\$method, \$this->key], \$args));\n} }\n"]);
        self::assertSame([], $r->findings);
        self::assertSame('xmlrpc-dynamic', $r->verdict());
        self::assertSame(['infusionsoft.php:4'], $r->endpoints);
        self::assertSame(['api_key'], $r->authKinds());
    }

    public function testAuthKinds(): void
    {
        $r = $this->scan([
            'a.php' => "<?php\n\$app = new iSDK; \$app->cfgCon('acme', \$key);\n",
            'b.php' => "<?php\n\$url = 'https://api.infusionsoft.com/crm/xmlrpc/v1?access_token=' . \$t;\n",
            'c.php' => "<?php\n\$h = ['X-Keap-API-Key: ' . \$sak];\n",
            'd.php' => "<?php\n\$is->refreshAccessToken();\n",
        ]);
        self::assertSame(['api_key', 'oauth', 'service_key'], $r->authKinds());
        self::assertSame('xmlrpc-dynamic', $r->verdict(), 'the OAuth XML-RPC URL alone means XML-RPC traffic');
    }

    public function testAuthHintsInSdkFilesAreIgnored(): void
    {
        $r = $this->scan(['isdk.php' => "<?php\nclass iSDK { var \$u = 'https://x.infusionsoft.com:443/api/xmlrpc'; }\n"]);
        self::assertSame([], $r->authKinds());
        self::assertSame([], $r->endpoints);
    }

    public function testVendorIsSkippedUnlessAsked(): void
    {
        $files = ['vendor/acme/lib/a.php' => "<?php\n\$c->query('ContactService.add', \$k, []);\n", 'app.php' => "<?php\necho 1;\n"];
        self::assertSame([], $this->scan($files)->findings);
        self::assertSame(['ContactService.add'], self::keys($this->scan($files, true)));
    }

    public function testNodeModulesAndGitAreSkippedAndOtherExtensionsScanned(): void
    {
        $r = $this->scan([
            'node_modules/x/a.php' => "<?php 'ContactService.add';",
            '.git/hooks/a.php' => "<?php 'ContactService.add';",
            'legacy/sync.inc' => "<?php \$c->query('ContactService.load', \$k, 1, []);",
            'drupal/keap.module' => "<?php \$c->query('ContactService.update', \$k, 1, []);",
            'view.phtml' => "<p><?php \$c->query('DataService.count', \$k, 'Contact', []); ?></p>",
            'notes.txt' => "ContactService.add",
        ]);
        self::assertSame(['ContactService.update', 'ContactService.load', 'DataService.count(Contact)'], self::keys($r), 'sorted by path');
        self::assertSame(3, $r->filesScanned);
    }

    public function testTestAndExamplePathsAreFlagged(): void
    {
        $r = $this->scan([
            'tests/SyncTest.php' => "<?php 'ContactService.add';",
            'examples/demo.php' => "<?php 'ContactService.add';",
            'src/Sync.php' => "<?php 'ContactService.add';",
        ]);
        $flags = [];
        foreach ($r->findings as $f) {
            $flags[$f->file] = $f->inTests;
        }
        self::assertSame(['examples/demo.php' => true, 'src/Sync.php' => false, 'tests/SyncTest.php' => true], $flags);
    }

    public function testFindingsSortedAndSnippetTruncated(): void
    {
        $long = str_repeat('x', 200);
        $r = $this->scan(['b.php' => "<?php\n\$c->query('ContactService.add', '{$long}');\n", 'a.php' => "<?php\n\n\$c->query('ContactService.load', 1);\n"]);
        self::assertSame(['a.php', 'b.php'], array_map(static fn ($f) => $f->file, $r->findings));
        self::assertSame(3, $r->findings[0]->line);
        self::assertSame(140, strlen($r->findings[1]->snippet));
        self::assertStringEndsWith('...', $r->findings[1]->snippet);
    }

    public function testBrokenPhpDoesNotCrash(): void
    {
        $r = $this->scan(['a.php' => "<?php\nfunction ( { 'ContactService.add' \n\$app->dsQuery(", 'b.php' => '']);
        self::assertSame(['ContactService.add'], self::keys($r));
    }

    public function testNotADirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new \KeapExit\Doctor\ProjectScanner(self::index()))->scan('/nonexistent/keap-doctor');
    }

    public function testDataServiceTableIsOnlyTakenFromTheSameCall(): void
    {
        $r = $this->scan(['a.php' => "<?php\n\$c->query('DataService.count', \$k, \$table, []);\nlog('Contact');\n"]);
        self::assertSame(['DataService.count'], self::keys($r));
    }
}
