<?php

declare(strict_types=1);

namespace KeapExit\Doctor;

final class Report
{
    /**
     * @param list<Finding> $findings  app call sites only
     * @param list<array{file: string, reason: string}> $sdkFiles
     * @param list<array{kind: string, file: string, line: int, snippet: string}> $auth
     * @param list<string> $clients  evidence keys found (isdk, php-sdk)
     * @param list<string> $skipped  files over the size limit
     * @param list<string> $endpoints  app file:line naming a Keap XML-RPC endpoint URL
     */
    public function __construct(
        public readonly string $root,
        public readonly int $filesScanned,
        public readonly array $findings,
        public readonly array $sdkFiles,
        public readonly array $auth,
        public readonly array $clients,
        public readonly array $skipped,
        private readonly MethodIndex $index,
        public readonly array $endpoints = [],
    ) {
    }

    /**
     * xmlrpc = app code calls named XML-RPC methods; xmlrpc-dynamic = app code talks to a Keap XML-RPC endpoint but builds
     * method names at runtime (e.g. a __call() wrapper); sdk-only = a client library is bundled but nothing calls it; none.
     */
    public function verdict(): string
    {
        return match (true) {
            $this->findings !== [] => 'xmlrpc',
            $this->endpoints !== [] => 'xmlrpc-dynamic',
            $this->sdkFiles !== [] => 'sdk-only',
            default => 'none',
        };
    }

    /** @return list<string> */
    public function services(): array
    {
        $services = array_values(array_unique(array_map(static fn (Finding $f): string => $f->service(), $this->findings)));
        sort($services);
        return $services;
    }

    /** @return list<string> distinct auth kinds: api_key, oauth, service_key */
    public function authKinds(): array
    {
        $kinds = array_values(array_unique(array_column($this->auth, 'kind')));
        sort($kinds);
        return $kinds;
    }

    /**
     * Call sites grouped by method(+table), worst verdict first.
     *
     * @return list<array{key: string, method: string, table: ?string, status: string, verified: string, bucket: string, action: string, ops: list<string>, note: string, sites: int, files: list<string>}>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->findings as $f) {
            $key = $f->key();
            if (!isset($groups[$key])) {
                $verdict = $this->index->verdict($f->method, $f->table);
                $bucket = EffortModel::bucket($verdict, $f->table);
                $groups[$key] = [
                    'key' => $key, 'method' => $f->method, 'table' => $f->table,
                    'status' => $verdict['status'], 'verified' => $verdict['verified'], 'bucket' => $bucket,
                    'action' => EffortModel::action($bucket), 'ops' => $verdict['ops'], 'note' => $verdict['note'],
                    'sites' => 0, 'files' => [],
                ];
            }
            $groups[$key]['sites']++;
            $groups[$key]['files'][] = $f->file . ':' . $f->line;
        }
        $list = array_values($groups);
        usort($list, static fn (array $a, array $b): int => [MethodIndex::rank($b['status']), $b['sites'], $a['key']] <=> [MethodIndex::rank($a['status']), $a['sites'], $b['key']]);
        return $list;
    }

    /** @return array{hours: float, low: float, high: float, auth_hours: float} */
    public function effort(): array
    {
        $groups = array_map(static fn (array $g): array => ['bucket' => $g['bucket'], 'sites' => $g['sites']], $this->groups());
        return EffortModel::estimate($groups, in_array('api_key', $this->authKinds(), true));
    }

    /** @return array<string, int> status => number of distinct methods */
    public function statusCounts(): array
    {
        $counts = ['exact' => 0, 'multi-call' => 0, 'partial' => 0, 'none' => 0, 'unknown' => 0];
        foreach ($this->groups() as $g) {
            $counts[$g['status']] = ($counts[$g['status']] ?? 0) + 1;
        }
        return $counts;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tool' => 'keap-doctor',
            'verdict' => $this->verdict(),
            'files_scanned' => $this->filesScanned,
            'call_sites' => count($this->findings),
            'services' => $this->services(),
            'clients' => $this->clients,
            'auth' => $this->authKinds(),
            'status_counts' => $this->statusCounts(),
            'effort_hours' => $this->effort(),
            'methods' => $this->groups(),
            'findings' => array_map(static fn (Finding $f): array => [
                'file' => $f->file, 'line' => $f->line, 'method' => $f->method, 'table' => $f->table,
                'via' => $f->via, 'in_tests' => $f->inTests, 'snippet' => $f->snippet,
            ], $this->findings),
            'sdk_files' => $this->sdkFiles,
            'endpoints' => $this->endpoints,
            'auth_evidence' => $this->auth,
            'skipped_large_files' => $this->skipped,
        ];
    }
}
