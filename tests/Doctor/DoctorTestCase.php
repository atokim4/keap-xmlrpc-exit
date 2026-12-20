<?php

declare(strict_types=1);

namespace KeapExit\Tests\Doctor;

use KeapExit\Doctor\Finding;
use KeapExit\Doctor\MethodIndex;
use KeapExit\Doctor\ProjectScanner;
use KeapExit\Doctor\Report;
use PHPUnit\Framework\TestCase;

/**
 * Builds throwaway projects from inline sources. All fixture code here is written for these tests.
 */
abstract class DoctorTestCase extends TestCase
{
    private static ?MethodIndex $index = null;

    /** @var list<string> */
    private array $dirs = [];

    protected static function index(): MethodIndex
    {
        return self::$index ??= MethodIndex::fromPackage();
    }

    /** @param array<string, string> $files relative path => contents */
    protected function project(array $files): string
    {
        $dir = sys_get_temp_dir() . '/keap-doctor-' . bin2hex(random_bytes(6));
        foreach ($files as $path => $contents) {
            $full = $dir . '/' . $path;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0777, true);
            }
            file_put_contents($full, $contents);
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $this->dirs[] = $dir;
        return $dir;
    }

    /** @param array<string, string> $files */
    protected function scan(array $files, bool $includeVendor = false): Report
    {
        return (new ProjectScanner(self::index(), $includeVendor))->scan($this->project($files));
    }

    /** @return list<string> "method" or "method(Table)" per finding, in report order */
    protected static function keys(Report $report): array
    {
        return array_map(static fn (Finding $f): string => $f->key(), $report->findings);
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            self::rmrf($dir);
        }
        $this->dirs = [];
    }

    private static function rmrf(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::rmrf($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
