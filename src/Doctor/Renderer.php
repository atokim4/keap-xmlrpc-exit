<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

final class Renderer
{
    public static function json(Report $report): string
    {
        return json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    public static function text(Report $report, bool $listSites = true): string
    {
        $out = [];
        $files = count(array_unique(array_map(static fn (Finding $f): string => $f->file, $report->findings)));
        $out[] = sprintf('keap-doctor: %d XML-RPC call site%s in %d file%s (%d PHP files scanned)',
            count($report->findings), count($report->findings) === 1 ? '' : 's', $files, $files === 1 ? '' : 's', $report->filesScanned);
        $out[] = sprintf('verdict: %s | services: %s | auth: %s',
            $report->verdict(), self::list($report->services()), self::list($report->authKinds()));
        if ($report->sdkFiles !== []) {
            $out[] = sprintf('bundled XML-RPC client files (not counted as call sites): %d, e.g. %s (%s)',
                count($report->sdkFiles), $report->sdkFiles[0]['file'], $report->sdkFiles[0]['reason']);
        }
        if ($report->findings === [] && $report->endpoints !== []) {
            $out[] = 'XML-RPC endpoint referenced at ' . implode(', ', array_slice($report->endpoints, 0, 3))
                . ': method names are built at runtime, so read those call paths by hand.';
        }
        if ($report->findings === []) {
            return implode("\n", $out) . "\n";
        }
        $counts = $report->statusCounts();
        $out[] = sprintf('atlas: %d exact, %d multi-call, %d partial, %d none, %d unknown (distinct methods)',
            $counts['exact'], $counts['multi-call'], $counts['partial'], $counts['none'], $counts['unknown']);
        $e = $report->effort();
        $out[] = sprintf('effort: ~%s h (%s-%s h), planning estimate incl. auth switch and a regression pass', self::h($e['hours']), self::h($e['low']), self::h($e['high']));
        $out[] = '';
        $out[] = sprintf('%-10s %5s  %-44s %-34s %s', 'STATUS', 'SITES', 'METHOD', 'REST v2', 'ACTION');
        foreach ($report->groups() as $g) {
            $out[] = sprintf('%-10s %5d  %-44s %-34s %s', $g['status'], $g['sites'], $g['key'], self::ops($g['ops']), $g['action']);
        }
        if ($listSites) {
            $out[] = '';
            $out[] = 'call sites:';
            foreach ($report->findings as $f) {
                $out[] = sprintf('  %s:%d  %s  [%s%s]', $f->file, $f->line, $f->key(), $f->via, $f->inTests ? ', test/example' : '');
            }
        }
        return implode("\n", $out) . "\n";
    }

    public static function markdown(Report $report): string
    {
        $out = ['# keap-doctor report', ''];
        $out[] = sprintf('- Verdict: **%s**, %d XML-RPC call sites, %d PHP files scanned', $report->verdict(), count($report->findings), $report->filesScanned);
        $out[] = '- Services: ' . self::list($report->services());
        $out[] = '- Auth evidence: ' . self::list($report->authKinds());
        if ($report->findings !== []) {
            $e = $report->effort();
            $out[] = sprintf('- Effort: ~%s h (%s-%s h), planning estimate', self::h($e['hours']), self::h($e['low']), self::h($e['high']));
            $out[] = '';
            $out[] = '| Status | Sites | XML-RPC method | REST v2 operations | Action | Atlas note |';
            $out[] = '|---|---:|---|---|---|---|';
            foreach ($report->groups() as $g) {
                $out[] = sprintf('| %s | %d | `%s` | %s | %s | %s |', $g['status'], $g['sites'], $g['key'],
                    $g['ops'] === [] ? '-' : implode(', ', array_map(static fn (string $o): string => '`' . $o . '`', $g['ops'])),
                    $g['action'], str_replace('|', '\\|', $g['note']));
            }
            $out[] = '';
            $out[] = '## Call sites';
            $out[] = '';
            foreach ($report->findings as $f) {
                $out[] = sprintf('- `%s:%d` `%s` (%s)', $f->file, $f->line, $f->key(), $f->via);
            }
        }
        $out[] = '';
        $out[] = 'Verdicts come from reading Keap\'s official REST v2 spec (swagger.yml), not from a live Keap account.';
        return implode("\n", $out) . "\n";
    }

    /** @param list<string> $items */
    private static function list(array $items): string
    {
        return $items === [] ? '-' : implode(', ', $items);
    }

    /** @param list<string> $ops */
    private static function ops(array $ops): string
    {
        if ($ops === []) {
            return '-';
        }
        $s = implode(',', $ops);
        return strlen($s) > 34 ? substr($s, 0, 31) . '...' : $s;
    }

    private static function h(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');
    }
}
