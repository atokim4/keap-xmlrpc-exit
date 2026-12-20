<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

/**
 * JSON state shared by every request of one stub server (php -S runs each request as a fresh script).
 * Writes are serialised with flock; ids come from per-collection sequences so they are stable across runs.
 */
final class StubState
{
    /** @var array<string, mixed> */
    public array $data;

    /** @var resource */
    private $handle;

    private function __construct(private readonly string $file)
    {
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open stub state ' . $file);
        }
        $this->handle = $handle;
        flock($this->handle, LOCK_EX);
        $raw = stream_get_contents($this->handle);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
        /** @var array<string, mixed> $decoded */
        $this->data = is_array($decoded) ? $decoded : [];
    }

    /**
     * Run $fn with an exclusive lock on the state; the state is saved afterwards.
     *
     * @template T
     * @param \Closure(self): T $fn
     * @return T
     */
    public static function transaction(string $file, \Closure $fn): mixed
    {
        $state = new self($file);
        try {
            $result = $fn($state);
            $state->save();
            return $result;
        } finally {
            $state->close();
        }
    }

    public function nextId(string $collection, int $start = 1): int
    {
        $seq = is_array($this->data['seq'] ?? null) ? $this->data['seq'] : [];
        $next = is_int($seq[$collection] ?? null) ? $seq[$collection] + 1 : $start;
        $seq[$collection] = $next;
        $this->data['seq'] = $seq;
        return $next;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function table(string $name): array
    {
        $table = $this->data['tables'][$name] ?? [];
        /** @var array<string, array<string, mixed>> */
        return is_array($table) ? $table : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    public function put(string $table, string $id, array $row): void
    {
        $this->data['tables'][$table][$id] = $row;
    }

    public function remove(string $table, string $id): void
    {
        unset($this->data['tables'][$table][$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function row(string $table, string $id): ?array
    {
        $row = $this->table($table)[$id] ?? null;
        return is_array($row) ? $row : null;
    }

    /**
     * Pop the first queued fault for an operation (set through the control endpoint).
     *
     * @return array<string, mixed>|null
     */
    public function takeFault(string $operation): ?array
    {
        $faults = is_array($this->data['faults'] ?? null) ? $this->data['faults'] : [];
        foreach ($faults as $i => $fault) {
            if (is_array($fault) && ($fault['op'] ?? null) === $operation) {
                $remaining = (int) ($fault['times'] ?? 1) - 1;
                if ($remaining > 0) {
                    $faults[$i]['times'] = $remaining;
                } else {
                    unset($faults[$i]);
                }
                $this->data['faults'] = array_values($faults);
                /** @var array<string, mixed> $fault */
                return $fault;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function record(array $entry): void
    {
        $this->data['log'][] = $entry;
    }

    private function save(): void
    {
        $json = json_encode($this->data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        ftruncate($this->handle, 0);
        rewind($this->handle);
        fwrite($this->handle, $json);
        fflush($this->handle);
    }

    private function close(): void
    {
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }
}
