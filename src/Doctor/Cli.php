<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * keap-doctor scan <dir> [--format text|json|markdown] [--include-vendor] [--no-sites] [--fail-on-xmlrpc]
 *
 * Exit codes: 0 ok, 1 XML-RPC found and --fail-on-xmlrpc given (for CI), 2 usage error.
 */
final class Cli
{
    private const USAGE = <<<'TXT'
        Usage: keap-doctor scan <dir> [options]

        Finds Keap (Infusionsoft) XML-RPC calls in a PHP codebase and maps each one to
        Keap REST v2 using the method atlas (Keap's official swagger.yml).

        Options:
          --format text|json|markdown   output format (default: text)
          --include-vendor              also scan vendor/ (skipped by default)
          --no-sites                    text format: hide the per-call-site list
          --fail-on-xmlrpc              exit 1 when any XML-RPC call is found (CI gate)
          -h, --help                    this help

        TXT;

    /**
     * @param list<string> $args
     * @param resource $stdout
     * @param resource $stderr
     */
    public static function main(array $args, $stdout, $stderr): int
    {
        if ($args === [] || in_array($args[0], ['-h', '--help', 'help'], true)) {
            fwrite($args === [] ? $stderr : $stdout, self::USAGE);
            return $args === [] ? 2 : 0;
        }
        if ($args[0] !== 'scan') {
            fwrite($stderr, "Unknown command '{$args[0]}'.\n\n" . self::USAGE);
            return 2;
        }

        $dir = null;
        $format = 'text';
        $includeVendor = false;
        $sites = true;
        $failOnXmlRpc = false;
        for ($i = 1; $i < count($args); $i++) {
            $arg = $args[$i];
            if ($arg === '--format' || str_starts_with($arg, '--format=')) {
                $format = $arg === '--format' ? ($args[++$i] ?? '') : substr($arg, strlen('--format='));
            } elseif ($arg === '--include-vendor') {
                $includeVendor = true;
            } elseif ($arg === '--no-sites') {
                $sites = false;
            } elseif ($arg === '--fail-on-xmlrpc') {
                $failOnXmlRpc = true;
            } elseif (str_starts_with($arg, '-')) {
                fwrite($stderr, "Unknown option {$arg}\n");
                return 2;
            } elseif ($dir === null) {
                $dir = $arg;
            } else {
                fwrite($stderr, "Only one directory can be scanned at a time.\n");
                return 2;
            }
        }
        if (!in_array($format, ['text', 'json', 'markdown'], true)) {
            fwrite($stderr, "--format must be text, json or markdown\n");
            return 2;
        }
        if ($dir === null || !is_dir($dir)) {
            fwrite($stderr, 'Not a directory: ' . ($dir ?? '(none)') . "\n");
            return 2;
        }

        $report = (new ProjectScanner(MethodIndex::fromPackage(), $includeVendor))->scan($dir);
        fwrite($stdout, match ($format) {
            'json' => Renderer::json($report),
            'markdown' => Renderer::markdown($report),
            default => Renderer::text($report, $sites),
        });
        return $failOnXmlRpc && $report->findings !== [] ? 1 : 0;
    }
}
