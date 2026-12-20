<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

/**
 * Walks a codebase, scans every PHP file, then keeps client-specific candidates only when the project proves that
 * client (iSDK class or cfgCon() somewhere; Infusionsoft\Infusionsoft referenced or required in composer.json).
 */
final class ProjectScanner
{
    public const EXTENSIONS = ['php', 'inc', 'module', 'phtml', 'php5'];

    private const SKIP_DIRS = ['.git', '.svn', '.hg', 'node_modules', '.idea'];

    private const MAX_BYTES = 2_000_000;

    private readonly FileScanner $files;

    public function __construct(private readonly MethodIndex $index, private readonly bool $includeVendor = false)
    {
        $this->files = new FileScanner($index);
    }

    public function scan(string $root): Report
    {
        $root = rtrim($root, '/');
        if (!is_dir($root)) {
            throw new \InvalidArgumentException("Not a directory: {$root}");
        }

        $results = [];
        $sources = [];
        $evidence = [];
        $skipped = [];
        foreach ($this->walk($root, '') as $relative) {
            $path = $root . '/' . $relative;
            if (basename($relative) === 'composer.json') {
                $composer = (string) file_get_contents($path);
                if (str_contains($composer, '"infusionsoft/php-sdk"')) {
                    $evidence['php-sdk'] = true;
                }
                continue;
            }
            $size = filesize($path);
            if ($size === false || $size > self::MAX_BYTES) {
                $skipped[] = $relative;
                continue;
            }
            $code = (string) file_get_contents($path);
            $result = $this->files->scan($relative, $code);
            $results[] = $result;
            $sources[] = $code;
            $evidence += $result->evidence;
        }

        // Second pass for app files when a bundled client defines wrappers the catalog does not know.
        $learned = [];
        foreach ($results as $result) {
            foreach ($result->wrapperAliases as $name => $method) {
                if ($this->index->isdkMethod($name) === null && !isset(MethodIndex::PHP_SDK_ACCESSORS[$name])) {
                    $learned[$name] ??= $method;
                }
            }
        }
        if ($learned !== []) {
            foreach ($results as $k => $result) {
                if ($result->role === 'app') {
                    $results[$k] = $this->files->scan($result->file, $sources[$k], $learned);
                }
            }
        }
        unset($sources);

        $findings = [];
        $sdkFiles = [];
        $auth = [];
        $endpoints = [];
        foreach ($results as $result) {
            if ($result->role === 'sdk') {
                $sdkFiles[] = ['file' => $result->file, 'reason' => (string) $result->sdkReason];
                continue;
            }
            array_push($findings, ...$result->findings);
            foreach ($result->candidates as [$finding, $requires]) {
                if (isset($evidence[$requires])) {
                    $findings[] = $finding;
                }
            }
            foreach ($result->endpoints as $line) {
                $endpoints[] = $result->file . ':' . $line;
            }
            foreach ($result->auth as $hint) {
                $auth[] = ['kind' => $hint['kind'], 'file' => $result->file, 'line' => $hint['line'], 'snippet' => $hint['snippet']];
            }
        }
        usort($findings, static fn (Finding $a, Finding $b): int => [$a->file, $a->line, $a->method] <=> [$b->file, $b->line, $b->method]);

        return new Report($root, count($results), $findings, $sdkFiles, $auth, array_keys($evidence), $skipped, $this->index, $endpoints);
    }

    /** @return \Generator<string> paths relative to $root, sorted for stable output */
    private function walk(string $root, string $prefix): \Generator
    {
        $entries = scandir($root . ($prefix === '' ? '' : '/' . $prefix));
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $relative = $prefix === '' ? $entry : $prefix . '/' . $entry;
            $full = $root . '/' . $relative;
            if (is_link($full)) {
                continue;
            }
            if (is_dir($full)) {
                if (in_array($entry, self::SKIP_DIRS, true) || (!$this->includeVendor && $entry === 'vendor')) {
                    continue;
                }
                yield from $this->walk($root, $relative);
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($ext, self::EXTENSIONS, true) || $entry === 'composer.json') {
                yield $relative;
            }
        }
    }
}
