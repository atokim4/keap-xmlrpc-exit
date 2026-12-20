<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

/**
 * Starts `php -S` with tests/Stub/router.php on a free port; one instance per test class.
 */
final class StubServer
{
    /** @var resource|null */
    private $process;

    public readonly string $stateFile;
    public readonly int $port;

    private function __construct()
    {
        $this->stateFile = (string) tempnam(sys_get_temp_dir(), 'keap-stub-');
        $this->port = self::freePort();
        $router = __DIR__ . '/router.php';
        $cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:' . $this->port, $router];
        $env = getenv() + ['KEAP_STUB_STATE' => $this->stateFile];
        $env['KEAP_STUB_STATE'] = $this->stateFile;
        $env['PHP_CLI_SERVER_WORKERS'] = '1';
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, dirname($router), $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start php -S');
        }
        $this->process = $process;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        $this->stop();
        throw new \RuntimeException('php -S did not start on port ' . $this->port);
    }

    public static function start(): self
    {
        return new self();
    }

    public function baseUrl(): string
    {
        return 'http://127.0.0.1:' . $this->port . '/crm';
    }

    public function xmlRpcUrl(): string
    {
        return $this->baseUrl() . '/xmlrpc/v1';
    }

    /**
     * @param array<string, mixed>|list<mixed> $payload
     * @return array<mixed>
     */
    public function control(string $method, string $action, array $payload = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . $this->port . '/__stub/' . $action);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $method === 'GET' ? null : json_encode((object) $payload, JSON_THROW_ON_ERROR),
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!is_string($raw) || $status !== 200) {
            throw new \RuntimeException('control ' . $action . ' failed: ' . $status . ' ' . (is_string($raw) ? $raw : ''));
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    }

    public function reset(): void
    {
        $this->control('POST', 'reset');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function seed(string $table, array $rows): void
    {
        $this->control('POST', 'seed', ['table' => $table, 'rows' => $rows]);
    }

    /**
     * @param array<string, mixed> $fault
     */
    public function fault(array $fault): void
    {
        $this->control('POST', 'fault', $fault);
    }

    /**
     * @return array<mixed>
     */
    public function state(): array
    {
        return $this->control('GET', 'state');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        if (is_file($this->stateFile)) {
            @unlink($this->stateFile);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new \RuntimeException('No free port: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
