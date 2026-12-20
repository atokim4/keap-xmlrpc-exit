<?php

declare(strict_types=1);

namespace KeapExit\Spec;

/**
 * Validates decoded JSON against OpenAPI 3.1 schemas from Keap's spec.
 * Supports the subset the Keap spec uses: $ref, allOf/oneOf/anyOf, type (incl. type lists),
 * nullable, enum, const, required, properties, additionalProperties, items,
 * minimum/maximum, minLength/maxLength, minItems/maxItems, format date/date-time/int32/int64.
 */
final class SchemaValidator
{
    private const MAX_DEPTH = 64;

    /**
     * @param array<string, mixed> $spec the decoded OpenAPI document
     */
    public function __construct(private readonly array $spec)
    {
    }

    public static function fromFile(?string $file = null): self
    {
        $file ??= dirname(__DIR__, 2) . '/resources/keap-rest-v2.json';
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read ' . $file);
        }
        $spec = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($spec)) {
            throw new \RuntimeException('Malformed spec ' . $file);
        }
        /** @var array<string, mixed> $spec */
        return new self($spec);
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaNamed(string $name): array
    {
        $components = $this->spec['components'] ?? null;
        $schemas = is_array($components) ? ($components['schemas'] ?? null) : null;
        $schema = is_array($schemas) ? ($schemas[$name] ?? null) : null;
        if (!is_array($schema)) {
            throw new \OutOfBoundsException('Unknown schema ' . $name);
        }
        /** @var array<string, mixed> $schema */
        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string> human-readable errors, empty when valid
     */
    public function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $errors = [];
        $this->check($value, $schema, $path, $errors, 0);
        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function check(mixed $value, array $schema, string $path, array &$errors, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            $errors[] = $path . ': schema nesting too deep';
            return;
        }
        $schema = $this->resolve($schema);

        if ($value === null && (($schema['nullable'] ?? false) === true || in_array('null', (array) ($schema['type'] ?? []), true))) {
            return;
        }
        foreach ($this->list($schema['allOf'] ?? []) as $sub) {
            $this->check($value, $sub, $path, $errors, $depth + 1);
        }
        foreach (['oneOf', 'anyOf'] as $keyword) {
            $alternatives = $this->list($schema[$keyword] ?? []);
            if ($alternatives === []) {
                continue;
            }
            $passed = false;
            foreach ($alternatives as $sub) {
                $subErrors = [];
                $this->check($value, $sub, $path, $subErrors, $depth + 1);
                if ($subErrors === []) {
                    $passed = true;
                    break;
                }
            }
            if (!$passed) {
                $errors[] = $path . ': matches none of ' . $keyword;
            }
        }

        $types = isset($schema['type']) ? array_values((array) $schema['type']) : [];
        if ($types !== [] && !$this->matchesAnyType($value, $types)) {
            $errors[] = sprintf('%s: expected %s, got %s', $path, implode('|', array_map(static fn (mixed $t): string => is_string($t) ? $t : '?', $types)), get_debug_type($value));
            return;
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $errors[] = $path . ': ' . var_export($value, true) . ' not in enum';
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = $path . ': must equal const';
        }
        if (is_string($value)) {
            $this->checkString($value, $schema, $path, $errors);
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = $path . ': below minimum ' . $schema['minimum'];
            }
            if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = $path . ': above maximum ' . $schema['maximum'];
            }
            if (($schema['format'] ?? null) === 'int32' && is_int($value) && ($value < -2147483648 || $value > 2147483647)) {
                $errors[] = $path . ': outside int32';
            }
        }
        if (is_array($value) && array_is_list($value) && $this->isArraySchema($schema, $types)) {
            $this->checkArray($value, $schema, $path, $errors, $depth);
        } elseif (is_array($value)) {
            $this->checkObject($value, $schema, $path, $errors, $depth);
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkString(string $value, array $schema, string $path, array &$errors): void
    {
        $length = mb_strlen($value);
        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = $path . ': shorter than ' . $schema['minLength'];
        }
        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = $path . ': longer than ' . $schema['maxLength'];
        }
        $format = $schema['format'] ?? null;
        if ($format === 'date-time' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            $errors[] = $path . ': not an ISO-8601 date-time';
        }
        if ($format === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            $errors[] = $path . ': not an ISO-8601 date';
        }
    }

    /**
     * @param list<mixed> $value
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkArray(array $value, array $schema, string $path, array &$errors, int $depth): void
    {
        if (isset($schema['minItems']) && is_int($schema['minItems']) && count($value) < $schema['minItems']) {
            $errors[] = $path . ': fewer than ' . $schema['minItems'] . ' items';
        }
        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && count($value) > $schema['maxItems']) {
            $errors[] = $path . ': more than ' . $schema['maxItems'] . ' items';
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            /** @var array<string, mixed> $items */
            $items = $schema['items'];
            foreach ($value as $i => $item) {
                $this->check($item, $items, $path . '[' . $i . ']', $errors, $depth + 1);
            }
        }
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkObject(array $value, array $schema, string $path, array &$errors, int $depth): void
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach ($required as $name) {
            if (is_string($name) && !array_key_exists($name, $value)) {
                $errors[] = $path . ': missing required "' . $name . '"';
            }
        }
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $additional = $schema['additionalProperties'] ?? true;
        foreach ($value as $key => $item) {
            $key = (string) $key;
            if (isset($properties[$key]) && is_array($properties[$key])) {
                /** @var array<string, mixed> $propSchema */
                $propSchema = $properties[$key];
                $this->check($item, $propSchema, $path . '.' . $key, $errors, $depth + 1);
            } elseif ($additional === false) {
                $errors[] = $path . ': unexpected property "' . $key . '"';
            } elseif (is_array($additional)) {
                /** @var array<string, mixed> $additional */
                $this->check($item, $additional, $path . '.' . $key, $errors, $depth + 1);
            }
        }
    }

    /**
     * @param list<mixed> $types
     */
    private function matchesAnyType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                // JSON {} decodes to [] in PHP, so an empty list is also an empty object
                'object' => is_array($value) && ($value === [] || !array_is_list($value)),
                'null' => $value === null,
                default => true,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<mixed> $types
     */
    private function isArraySchema(array $schema, array $types): bool
    {
        return in_array('array', $types, true) || isset($schema['items']);
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function resolve(array $schema): array
    {
        $seen = 0;
        while (isset($schema['$ref']) && is_string($schema['$ref'])) {
            if (++$seen > 32 || !str_starts_with($schema['$ref'], '#/components/schemas/')) {
                throw new \RuntimeException('Unresolvable $ref ' . $schema['$ref']);
            }
            $siblings = $schema;
            unset($siblings['$ref']);
            $schema = array_merge($this->schemaNamed(substr($schema['$ref'], strlen('#/components/schemas/'))), $siblings);
        }
        return $schema;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $out[] = $item;
            }
        }
        return $out;
    }
}
