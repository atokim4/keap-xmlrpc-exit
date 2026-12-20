<?php

declare(strict_types=1);

namespace KeapExit\Tests\Doctor;

use KeapExit\Doctor\Cli;

final class CliTest extends DoctorTestCase
{
    /** @param list<string> $args @return array{0: int, 1: string, 2: string} */
    private static function cli(array $args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = Cli::main($args, $out, $err);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    private function sample(): string
    {
        return $this->project([
            'src/Sync.php' => "<?php\n\$app = new iSDK();\n\$app->cfgCon('acme', \$key);\n\$app->dsQuery('Contact', 1000, 0, ['Email' => '%'], ['Id', 'Email']);\n\$app->runAS(\$cid, 12);\n\$app->grpAssign(\$cid, 7);\n",
            'vendor/x/y.php' => "<?php 'ContactService.add';",
        ]);
    }

    public function testUsageAndErrors(): void
    {
        [$code, , $err] = self::cli([]);
        self::assertSame(2, $code);
        self::assertStringContainsString('Usage: keap-doctor scan', $err);
        [$code, $out] = self::cli(['--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('--fail-on-xmlrpc', $out);
        self::assertSame(2, self::cli(['lint', '.'])[0]);
        self::assertSame(2, self::cli(['scan'])[0]);
        self::assertSame(2, self::cli(['scan', '/nonexistent/x'])[0]);
        self::assertSame(2, self::cli(['scan', '.', '--bogus'])[0]);
        self::assertSame(2, self::cli(['scan', '.', '--format', 'xml'])[0]);
        self::assertSame(2, self::cli(['scan', '.', '.'])[0]);
    }

    public function testTextOutput(): void
    {
        [$code, $out] = self::cli(['scan', $this->sample()]);
        self::assertSame(0, $code);
        self::assertStringContainsString('keap-doctor: 3 XML-RPC call sites in 1 file', $out);
        self::assertStringContainsString('verdict: xmlrpc | services: ContactService, DataService | auth: api_key', $out);
        self::assertMatchesRegularExpression('/^none\s+1\s+ContactService\.runActionSequence/m', $out);
        self::assertStringContainsString('src/Sync.php:4  DataService.query(Contact)  [isdk]', $out);
        self::assertStringNotContainsString('vendor/', $out);
        [, $quiet] = self::cli(['scan', $this->sample(), '--no-sites']);
        self::assertStringNotContainsString('call sites:', $quiet);
    }

    public function testJsonOutputAndVendorFlag(): void
    {
        [, $out] = self::cli(['scan', $this->sample(), '--format=json', '--include-vendor']);
        $data = json_decode($out, true);
        self::assertIsArray($data);
        self::assertSame(4, $data['call_sites']);
        self::assertSame('xmlrpc', $data['verdict']);
        self::assertGreaterThan(0, $data['effort_hours']['hours']);
    }

    public function testMarkdownOutput(): void
    {
        [, $out] = self::cli(['scan', $this->sample(), '--format', 'markdown']);
        self::assertStringStartsWith('# keap-doctor report', $out);
        self::assertStringContainsString('| Status | Sites | XML-RPC method |', $out);
        self::assertStringContainsString('`ContactService.addToGroup`', $out);
        self::assertStringContainsString('not from a live Keap account', $out);
    }

    public function testFailOnXmlRpc(): void
    {
        self::assertSame(1, self::cli(['scan', $this->sample(), '--fail-on-xmlrpc'])[0]);
        $clean = $this->project(['a.php' => "<?php echo 'hi';"]);
        [$code, $out] = self::cli(['scan', $clean, '--fail-on-xmlrpc']);
        self::assertSame(0, $code);
        self::assertStringContainsString('verdict: none', $out);
    }

    public function testDynamicTextHint(): void
    {
        $dir = $this->project(['a.php' => "<?php \$c = new IXR_Client('https://' . \$s . '.infusionsoft.com/api/xmlrpc');"]);
        [, $out] = self::cli(['scan', $dir]);
        self::assertStringContainsString('verdict: xmlrpc-dynamic', $out);
        self::assertStringContainsString('method names are built at runtime', $out);
    }

    public function testBinaryRuns(): void
    {
        $php = PHP_BINARY;
        $bin = dirname(__DIR__, 2) . '/bin/keap-doctor';
        exec(escapeshellarg($php) . ' ' . escapeshellarg($bin) . ' scan ' . escapeshellarg($this->sample()) . ' --format json 2>&1', $lines, $code);
        self::assertSame(0, $code, implode("\n", $lines));
        $data = json_decode(implode("\n", $lines), true);
        self::assertIsArray($data);
        self::assertSame(3, $data['call_sites']);
    }
}
