<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

/**
 * Routes "METHOD /rest/v2/..." to an operationId using only the paths in Keap's official spec.
 * Templates with more literal segments win, so `/tags/-/contacts` beats `/tags/{tag_id}/contacts`.
 */
final class SpecRouter
{
    /** @var list<array{regex: string, method: string, operationId: string, params: list<string>, literals: int, op: array<string, mixed>, template: string}> */
    private array $routes = [];

    /**
     * @param array<string, mixed> $spec
     */
    public function __construct(private readonly array $spec)
    {
        $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];
        foreach ($paths as $template => $methods) {
            if (!is_array($methods)) {
                continue;
            }
            foreach ($methods as $method => $op) {
                if (!is_array($op) || !is_string($op['operationId'] ?? null)) {
                    continue;
                }
                $params = [];
                $regex = preg_replace_callback('/\{([A-Za-z0-9_]+)\}|[^{]+/', static function (array $m) use (&$params): string {
                    if (isset($m[1]) && $m[1] !== '') {
                        $params[] = $m[1];
                        return '([^/:]+)';
                    }
                    return preg_quote($m[0], '#');
                }, (string) $template);
                /** @var array<string, mixed> $op */
                $this->routes[] = [
                    'regex' => '#^' . $regex . '$#',
                    'method' => strtoupper((string) $method),
                    'operationId' => $op['operationId'],
                    'params' => $params,
                    'literals' => substr_count((string) $template, '/') - count($params),
                    'op' => $op,
                    'template' => (string) $template,
                ];
            }
        }
        usort($this->routes, static fn (array $a, array $b): int => [$b['literals'], strlen($b['template'])] <=> [$a['literals'], strlen($a['template'])]);
    }

    /**
     * @return array{operationId: string, params: array<string, string>, op: array<string, mixed>, template: string}|null
     */
    public function match(string $method, string $path): ?array
    {
        $method = strtoupper($method);
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method || preg_match($route['regex'], $path, $m) !== 1) {
                continue;
            }
            $params = [];
            foreach ($route['params'] as $i => $name) {
                $params[$name] = rawurldecode($m[$i + 1]);
            }
            return ['operationId' => $route['operationId'], 'params' => $params, 'op' => $route['op'], 'template' => $route['template']];
        }
        return null;
    }

    public function pathExists(string $path): bool
    {
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $op
     * @return array<string, mixed>|null schema of the JSON request body
     */
    public function requestSchema(array $op): ?array
    {
        $body = $op['requestBody'] ?? null;
        if (is_array($body) && isset($body['$ref']) && is_string($body['$ref'])) {
            $body = $this->ref($body['$ref']);
        }
        $schema = is_array($body) ? ($body['content']['application/json']['schema'] ?? null) : null;
        /** @var array<string, mixed>|null $schema */
        return is_array($schema) ? $schema : null;
    }

    /**
     * @param array<string, mixed> $op
     */
    public function requestBodyRequired(array $op): bool
    {
        $body = $op['requestBody'] ?? null;
        return is_array($body) && ($body['required'] ?? false) === true;
    }

    /**
     * @param array<string, mixed> $op
     * @return array<string, mixed>|null schema of the JSON response for $status (null = no body declared)
     */
    public function responseSchema(array $op, int $status): ?array
    {
        $responses = is_array($op['responses'] ?? null) ? $op['responses'] : [];
        $response = $responses[(string) $status] ?? null;
        if (is_array($response) && isset($response['$ref']) && is_string($response['$ref'])) {
            $response = $this->ref($response['$ref']);
        }
        $schema = is_array($response) ? ($response['content']['application/json']['schema'] ?? null) : null;
        /** @var array<string, mixed>|null $schema */
        return is_array($schema) ? $schema : null;
    }

    /**
     * @param array<string, mixed> $op
     * @return list<int>
     */
    public function successStatuses(array $op): array
    {
        $responses = is_array($op['responses'] ?? null) ? $op['responses'] : [];
        $codes = [];
        foreach (array_keys($responses) as $code) {
            if (preg_match('/^2\d\d$/', (string) $code) === 1) {
                $codes[] = (int) $code;
            }
        }
        return $codes;
    }

    /**
     * @param array<string, mixed> $op
     * @return array<string, array<string, mixed>> query parameter name => parameter object
     */
    public function queryParameters(array $op): array
    {
        $out = [];
        foreach (is_array($op['parameters'] ?? null) ? $op['parameters'] : [] as $param) {
            if (is_array($param) && isset($param['$ref']) && is_string($param['$ref'])) {
                $param = $this->ref($param['$ref']);
            }
            if (is_array($param) && ($param['in'] ?? null) === 'query' && is_string($param['name'] ?? null)) {
                /** @var array<string, mixed> $param */
                $out[$param['name']] = $param;
            }
        }
        return $out;
    }

    /**
     * Filter field names documented for this operation's `filter` parameter (backticked words).
     *
     * @param array<string, mixed> $op
     * @return list<string>
     */
    public function filterFields(array $op): array
    {
        $param = $this->queryParameters($op)['filter'] ?? null;
        $description = is_array($param) && is_string($param['description'] ?? null) ? $param['description'] : '';
        preg_match_all('/`([a-z_]+)`/', $description, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * @return array<string, mixed>
     */
    private function ref(string $ref): array
    {
        $node = $this->spec;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $node = is_array($node) ? ($node[$part] ?? null) : null;
        }
        /** @var array<string, mixed> */
        return is_array($node) ? $node : [];
    }
}
