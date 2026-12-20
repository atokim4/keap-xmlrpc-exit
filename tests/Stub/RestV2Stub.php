<?php

declare(strict_types=1);

namespace KeapExit\Tests\Stub;

use KeapExit\Spec\SchemaValidator;

/**
 * Keap REST v2 stub routed and validated entirely from the official swagger.yml:
 *  - unknown paths 404, wrong verbs 405, unknown query parameters 400, filter fields outside the documented list 400;
 *  - every JSON request body is validated against its requestBody schema (400 on violation);
 *  - every response body is validated against the declared response schema; a violation is a stub bug and
 *    answers 500 so tests fail loudly instead of drifting from the spec.
 * Operations without a handler answer 501 with their operationId.
 * Faults (429 + Retry-After, 5xx, missing next_page_token) are queued through POST /__stub/fault.
 */
final class RestV2Stub
{
    private const DEFAULT_PAGE_SIZE = 100;
    private const CLOCK_START = 1796083200; // 2026-12-01T00:00:00Z, deterministic clock (+1 s per write)

    /** @var array<string, string> operationId => handler method */
    private const HANDLERS = [
        'createContact' => 'createContact', 'getContact' => 'getContact', 'updateContact' => 'updateContact',
        'deleteContact' => 'deleteContact', 'listContacts' => 'listContacts', 'mergeContacts' => 'mergeContacts',
        'createTag' => 'createTag', 'getTag' => 'getTag', 'listTags' => 'listTags', 'applyTags' => 'applyTags',
        'removeTags' => 'removeTags', 'listTagsForContact' => 'listTagsForContact', 'listContactsWithTagId' => 'listContactsWithTagId',
        'getEmailAddressStatus' => 'getEmailAddressStatus', 'updateEmailAddressOptStatus' => 'updateEmailAddressOptStatus',
        'createOrder' => 'createOrder', 'getOrder' => 'getOrder', 'listOrders' => 'listOrders', 'createOrderItem' => 'createOrderItem',
        'createPaymentForAnOrder' => 'createPaymentForAnOrder', 'listOrderPayments' => 'listOrderPayments',
        'createProduct' => 'createProduct', 'getProduct' => 'getProduct', 'listProducts' => 'listProducts',
        'updateProduct' => 'updateProduct', 'deleteProduct' => 'deleteProduct', 'updateTag' => 'updateTag', 'deleteTag' => 'deleteTag',
        'getSubscription' => 'getSubscription', 'listSubscriptions' => 'listSubscriptions',
    ];

    private StubState $state;

    public function __construct(
        private readonly SpecRouter $router,
        private readonly SchemaValidator $validator,
        private readonly string $stateFile,
        private readonly string $basePath = '/crm',
    ) {
    }

    public static function fromSpecFile(string $stateFile, ?string $specFile = null): self
    {
        $specFile ??= dirname(__DIR__, 2) . '/resources/keap-rest-v2.json';
        $spec = json_decode((string) file_get_contents($specFile), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $spec */
        return new self(new SpecRouter($spec), new SchemaValidator($spec), $stateFile);
    }

    /**
     * @return list<string> operationIds this stub implements
     */
    public static function implementedOperations(): array
    {
        return array_keys(self::HANDLERS);
    }

    /**
     * @param array<string, string> $headers lower-case names
     */
    public function handle(string $method, string $uri, array $headers, string $body): StubResponse
    {
        $method = strtoupper($method);
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $query = self::parseQuery((string) parse_url($uri, PHP_URL_QUERY));
        if (str_starts_with($path, $this->basePath . '/')) {
            $path = substr($path, strlen($this->basePath));
        }

        $auth = $headers['authorization'] ?? '';
        if (preg_match('/^Bearer \S+$/', $auth) !== 1 && ($headers['x-keap-api-key'] ?? '') === '') {
            return StubResponse::error(401, 'Missing or invalid credentials', 'UNAUTHENTICATED');
        }
        $route = $this->router->match($method, $path);
        if ($route === null) {
            return $this->router->pathExists($path)
                ? StubResponse::error(405, $method . ' not allowed on ' . $path, 'METHOD_NOT_ALLOWED')
                : StubResponse::error(404, 'No such path ' . $path, 'NOT_FOUND');
        }
        $op = $route['op'];
        $operationId = $route['operationId'];

        return StubState::transaction($this->stateFile, function (StubState $state) use ($method, $path, $query, $body, $op, $operationId, $route): StubResponse {
            $this->state = $state;
            $response = $this->dispatch($method, $path, $query, $body, $op, $operationId, $route['params']);
            $state->record(['api' => 'rest', 'op' => $operationId, 'method' => $method, 'path' => $path, 'query' => $query, 'status' => $response->status]);
            return $response;
        });
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $op
     * @param array<string, string> $params
     */
    private function dispatch(string $method, string $path, array $query, string $body, array $op, string $operationId, array $params): StubResponse
    {
        $declared = $this->router->queryParameters($op);
        foreach ($query as $name => $value) {
            if (!isset($declared[$name])) {
                return $this->requestError($operationId, 'Unknown query parameter "' . $name . '"');
            }
            $schema = is_array($declared[$name]['schema'] ?? null) ? $declared[$name]['schema'] : [];
            $typed = ($schema['type'] ?? null) === 'integer' && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $value;
            if (($schema['type'] ?? null) === 'array') {
                $typed = $value === '' ? [] : explode(',', $value);
            }
            /** @var array<string, mixed> $schema */
            $errors = $this->validator->validate($typed, $schema, $name);
            if ($errors !== []) {
                return $this->requestError($operationId, implode('; ', $errors));
            }
        }

        $payload = null;
        $requestSchema = $this->router->requestSchema($op);
        if ($requestSchema !== null && ($body !== '' || $this->router->requestBodyRequired($op))) {
            try {
                $payload = json_decode($body === '' ? 'null' : $body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return $this->requestError($operationId, 'Body is not JSON: ' . $e->getMessage());
            }
            $errors = $this->validator->validate($payload, $requestSchema, 'body');
            if ($errors !== []) {
                return $this->requestError($operationId, implode('; ', $errors));
            }
        }

        $fault = $this->state->takeFault($operationId);
        if ($fault !== null && isset($fault['status'])) {
            $headers = isset($fault['retry_after']) ? ['Retry-After' => (string) $fault['retry_after']] : [];
            return StubResponse::error((int) $fault['status'], 'Injected fault', 'RESOURCE_EXHAUSTED', $headers);
        }

        $handler = self::HANDLERS[$operationId] ?? null;
        if ($handler === null) {
            return StubResponse::error(501, 'Stub has no handler for ' . $operationId, 'UNIMPLEMENTED');
        }
        try {
            /** @var array{0: int, 1: mixed} $result */
            $result = $this->{$handler}($params, $query, is_array($payload) ? $payload : []);
        } catch (StubException $e) {
            return StubResponse::error($e->status, $e->getMessage(), $e->statusText);
        }
        [$status, $out] = $result;
        if ($fault !== null && ($fault['kind'] ?? null) === 'drop_next_page_token' && is_array($out)) {
            unset($out['next_page_token']);
        }

        if (!in_array($status, $this->router->successStatuses($op), true)) {
            return $this->stubBug($operationId, 'status ' . $status . ' is not declared in the spec');
        }
        $responseSchema = $this->router->responseSchema($op, $status);
        if ($responseSchema === null) {
            return new StubResponse($status);
        }
        // validate exactly what a client receives (the JSON round-trip), not PHP-side objects
        $wire = json_decode((string) json_encode($out, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
        $errors = $this->validator->validate($wire, $responseSchema, 'response');
        if ($errors !== []) {
            return $this->stubBug($operationId, implode('; ', $errors));
        }
        return StubResponse::json($status, $out);
    }

    private function requestError(string $operationId, string $message): StubResponse
    {
        $this->state->data['request_errors'][] = ['op' => $operationId, 'error' => $message];
        return StubResponse::error(400, $message);
    }

    private function stubBug(string $operationId, string $message): StubResponse
    {
        $this->state->data['stub_bugs'][] = ['op' => $operationId, 'error' => $message];
        return StubResponse::error(500, 'STUB BUG (response violates spec): ' . $message, 'INTERNAL');
    }

    /**
     * Query strings as the official SDK and the shim send them; repeated keys are joined with ','.
     *
     * @return array<string, string>
     */
    public static function parseQuery(string $query): array
    {
        $out = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            $key = str_ends_with($key, '[]') ? substr($key, 0, -2) : $key;
            $value = urldecode($value);
            $out[$key] = isset($out[$key]) ? $out[$key] . ',' . $value : $value;
        }
        return $out;
    }

    private function now(): string
    {
        $tick = $this->state->nextId('clock', 0);
        return gmdate('Y-m-d\TH:i:s\Z', self::CLOCK_START + $tick);
    }

    // ---------------------------------------------------------------- shared helpers

    /**
     * @param array<string, string> $query
     */
    private function filterFor(string $operationId, array $query): FilterExpression
    {
        $route = null;
        foreach ($this->opPaths() as [$m, $p, $id]) {
            if ($id === $operationId) {
                $route = $this->router->match($m, $p);
                break;
            }
        }
        $allowed = $route === null ? [] : $this->router->filterFields($route['op']);
        return new FilterExpression($query['filter'] ?? '', $allowed);
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function opPaths(): array
    {
        return [
            ['GET', '/rest/v2/contacts', 'listContacts'],
            ['GET', '/rest/v2/tags', 'listTags'],
            ['GET', '/rest/v2/orders', 'listOrders'],
            ['GET', '/rest/v2/products', 'listProducts'],
            ['GET', '/rest/v2/subscriptions', 'listSubscriptions'],
            ['GET', '/rest/v2/contacts/1/tags', 'listTagsForContact'],
            ['GET', '/rest/v2/tags/1/contacts', 'listContactsWithTagId'],
            ['GET', '/rest/v2/orders/1/payments', 'listOrderPayments'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $orderFields
     * @param array<string, string> $query
     * @return array{list<array<string, mixed>>, string|null}
     */
    private function page(array $rows, array $query, array $orderFields, string $defaultOrder = 'id'): array
    {
        $orderBy = trim($query['order_by'] ?? $defaultOrder);
        $parts = preg_split('/\s+/', $orderBy) ?: [$defaultOrder];
        $field = $parts[0];
        $direction = strtolower($parts[1] ?? 'asc');
        if (!in_array($field, $orderFields, true) || !in_array($direction, ['asc', 'desc'], true)) {
            throw new StubException(400, 'Invalid order_by "' . $orderBy . '"');
        }
        usort($rows, static function (array $a, array $b) use ($field): int {
            $x = $a[$field] ?? null;
            $y = $b[$field] ?? null;
            if (is_numeric($x) && is_numeric($y)) {
                return [(int) $x, (int) ($a['id'] ?? 0)] <=> [(int) $y, (int) ($b['id'] ?? 0)];
            }
            return [(string) (is_scalar($x) ? $x : ''), (int) ($a['id'] ?? 0)] <=> [(string) (is_scalar($y) ? $y : ''), (int) ($b['id'] ?? 0)];
        });
        if ($direction === 'desc') {
            $rows = array_reverse($rows);
        }
        $size = isset($query['page_size']) && (int) $query['page_size'] > 0 ? (int) $query['page_size'] : self::DEFAULT_PAGE_SIZE;
        $offset = 0;
        if (($query['page_token'] ?? '') !== '') {
            $decoded = json_decode((string) base64_decode(strtr($query['page_token'], '-_', '+/'), true), true);
            if (!is_array($decoded) || !is_int($decoded['o'] ?? null)) {
                throw new StubException(400, 'Invalid page_token');
            }
            $offset = $decoded['o'];
        }
        $slice = array_slice($rows, $offset, $size);
        // A full page always carries a token (the next page may be empty); a short page ends the listing.
        $token = count($slice) === $size ? rtrim(strtr(base64_encode((string) json_encode(['o' => $offset + $size])), '+/', '-_'), '=') : null;
        return [array_values($slice), $token];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function listBody(string $key, array $items, ?string $token): array
    {
        $out = [$key => $items];
        if ($token !== null) {
            $out['next_page_token'] = $token;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function mustRow(string $table, string $id, string $what): array
    {
        $row = $this->state->row($table, $id);
        if ($row === null) {
            throw new StubException(404, $what . ' ' . $id . ' not found', 'NOT_FOUND');
        }
        return $row;
    }

    // ---------------------------------------------------------------- contacts

    /**
     * @param array<string, string> $params
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     * @return array{int, mixed}
     */
    private function createContact(array $params, array $query, array $body): array
    {
        $option = $query['duplicate_option'] ?? null;
        if ($option !== null) {
            $existing = $this->findDuplicate($body, $option);
            if ($existing !== null) {
                return [200, $this->renderContact($this->writeContact($existing, $body, null), $query)];
            }
        }
        $id = (string) $this->state->nextId('contacts');
        $now = $this->now();
        $contact = ['id' => $id, 'create_time' => $now, 'update_time' => $now, 'tag_ids' => [], 'source_type' => 'API'];
        return [201, $this->renderContact($this->writeContact($contact, $body, null), $query)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private function findDuplicate(array $body, string $option): ?array
    {
        $email = self::primaryEmail($body);
        if ($email === null) {
            return null;
        }
        foreach ($this->state->table('contacts') as $contact) {
            if (strcasecmp((string) self::primaryEmail($contact), $email) !== 0) {
                continue;
            }
            if ($option !== 'Email' && (strcasecmp((string) ($contact['given_name'] ?? ''), (string) ($body['given_name'] ?? '')) !== 0
                || strcasecmp((string) ($contact['family_name'] ?? ''), (string) ($body['family_name'] ?? '')) !== 0)) {
                continue;
            }
            if ($option === 'EmailAndNameAndCompany' && ($contact['company']['id'] ?? null) !== ($body['company']['id'] ?? null)) {
                continue;
            }
            return $contact;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $contact
     */
    private static function primaryEmail(array $contact): ?string
    {
        foreach (is_array($contact['email_addresses'] ?? null) ? $contact['email_addresses'] : [] as $email) {
            if (is_array($email) && ($email['field'] ?? 'EMAIL1') === 'EMAIL1' && is_string($email['email'] ?? null)) {
                return $email['email'];
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $body
     * @param list<string>|null $mask
     * @return array<string, mixed>
     */
    private function writeContact(array $contact, array $body, ?array $mask): array
    {
        foreach ($body as $key => $value) {
            if ($mask !== null && !in_array($key, $mask, true)) {
                continue;
            }
            if ($key === 'email_addresses' && is_array($value)) {
                $value = array_map(function (mixed $e): mixed {
                    if (!is_array($e) || !is_string($e['email'] ?? null)) {
                        return $e;
                    }
                    $status = $this->emailStatus($e['email']);
                    return ['email' => $e['email'], 'field' => $e['field'] ?? 'EMAIL1', 'is_opt_in' => $status['opted_in'], 'email_opt_status' => $status['status']];
                }, $value);
            }
            if ($key === 'origin' || $key === 'utm_parameters') {
                continue; // write-only request shapes, not echoed by the Contact schema
            }
            $contact[$key] = $value;
        }
        $contact['update_time'] = $this->now();
        $this->state->put('contacts', (string) $contact['id'], $contact);
        return $contact;
    }

    /**
     * @param array<string, mixed> $contact
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function renderContact(array $contact, array $query): array
    {
        $contact['tag_ids'] = array_values(array_map('strval', is_array($contact['tag_ids'] ?? null) ? $contact['tag_ids'] : []));
        unset($contact['tag_applied']);
        if (($query['fields'] ?? '') === '') {
            return $contact;
        }
        $fields = array_map('trim', explode(',', $query['fields']));
        $fields[] = 'id';
        return array_intersect_key($contact, array_flip($fields));
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function getContact(array $params, array $query, array $body): array
    {
        return [200, $this->renderContact($this->mustRow('contacts', $params['contact_id'], 'Contact'), $query)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function updateContact(array $params, array $query, array $body): array
    {
        $contact = $this->mustRow('contacts', $params['contact_id'], 'Contact');
        $mask = ($query['update_mask'] ?? '') !== '' ? array_map('trim', explode(',', $query['update_mask'])) : null;
        return [200, $this->renderContact($this->writeContact($contact, $body, $mask), $query)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function deleteContact(array $params, array $query, array $body): array
    {
        $this->mustRow('contacts', $params['contact_id'], 'Contact');
        $this->state->remove('contacts', $params['contact_id']);
        return [204, null];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function mergeContacts(array $params, array $query, array $body): array
    {
        $keepId = (string) $body['contact_id'];
        $dropId = (string) $body['duplicate_contact_id'];
        if ($keepId === $dropId) {
            throw new StubException(400, 'contact_id and duplicate_contact_id must differ');
        }
        $keep = $this->mustRow('contacts', $keepId, 'Contact');
        $drop = $this->mustRow('contacts', $dropId, 'Contact');
        foreach ($drop as $key => $value) {
            if (!array_key_exists($key, $keep) || $keep[$key] === '' || $keep[$key] === [] || $keep[$key] === null) {
                $keep[$key] = $value;
            }
        }
        $keep['id'] = $keepId;
        $keep['tag_ids'] = array_values(array_unique(array_merge((array) ($keep['tag_ids'] ?? []), (array) ($drop['tag_ids'] ?? []))));
        $keep['update_time'] = $this->now();
        $this->state->put('contacts', $keepId, $keep);
        $this->state->remove('contacts', $dropId);
        return [200, $this->renderContact($keep, $query)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listContacts(array $params, array $query, array $body): array
    {
        $filter = $this->filterFor('listContacts', $query);
        $emails = static fn (array $c): array => array_values(array_filter(array_map(static fn (mixed $e): ?string => is_array($e) && is_string($e['email'] ?? null) ? $e['email'] : null, (array) ($c['email_addresses'] ?? []))));
        $accessors = [
            'email' => $emails,
            'given_name' => static fn (array $c): ?string => $c['given_name'] ?? null,
            'family_name' => static fn (array $c): ?string => $c['family_name'] ?? null,
            'middle_name' => static fn (array $c): ?string => $c['middle_name'] ?? null,
            'ids' => static fn (array $c): string => (string) $c['id'],
            'contact_ids' => static fn (array $c): string => (string) $c['id'],
            'contact_id' => static fn (array $c): string => (string) $c['id'],
            'company_id' => static fn (array $c): ?string => isset($c['company']['id']) ? (string) $c['company']['id'] : null,
            'start_update_time' => static fn (array $c): ?string => $c['update_time'] ?? null,
            'website' => static fn (array $c): ?string => $c['website'] ?? null,
            'city' => static fn (array $c): ?string => self::billing($c)['locality'] ?? null,
            'state' => static fn (array $c): ?string => self::billing($c)['region'] ?? null,
        ];
        $rows = [];
        foreach ($this->state->table('contacts') as $contact) {
            if ($this->contactFilter($filter, $contact, $accessors)) {
                $rows[] = $this->renderContact($contact, $query);
            }
        }
        $sortable = array_map(static fn (array $c): array => $c + ['email' => self::primaryEmail($c)], $rows);
        [$items, $token] = $this->page($sortable, $query, ['id', 'create_time', 'email', 'update_time']);
        $items = array_map(fn (array $c): array => $this->renderContact($this->mustRow('contacts', (string) $c['id'], 'Contact'), $query), $items);
        return [200, self::listBody('contacts', $items, $token)];
    }

    /**
     * The primary (BILLING) address that the spec's `city`/`state` filters read.
     *
     * @param array<string, mixed> $contact
     * @return array<string, mixed>
     */
    private static function billing(array $contact): array
    {
        foreach (is_array($contact['addresses'] ?? null) ? $contact['addresses'] : [] as $a) {
            if (is_array($a) && ($a['field'] ?? null) === 'BILLING') {
                return $a;
            }
        }
        return [];
    }

    /**
     * start_update_time / end_update_time are range bounds, not equality, in the spec.
     *
     * @param array<string, mixed> $contact
     * @param array<string, \Closure> $accessors
     */
    private function contactFilter(FilterExpression $filter, array $contact, array $accessors): bool
    {
        $plain = [];
        foreach ($filter->clauses as $clause) {
            $update = (string) ($contact['update_time'] ?? '');
            if ($clause['field'] === 'start_update_time') {
                if (strcmp($update, $clause['value']) < 0) {
                    return false;
                }
                continue;
            }
            if ($clause['field'] === 'end_update_time') {
                if (strcmp($update, $clause['value']) > 0) {
                    return false;
                }
                continue;
            }
            $plain[] = $clause['field'] . $clause['op'] . $clause['value'];
        }
        return (new FilterExpression(implode(';', $plain), array_keys($accessors)))->matches($contact, $accessors);
    }

    // ---------------------------------------------------------------- tags

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function createTag(array $params, array $query, array $body): array
    {
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if ($name === '') {
            throw new StubException(400, 'Tag name is required');
        }
        $id = (string) $this->state->nextId('tags');
        $now = $this->now();
        $tag = ['id' => $id, 'name' => $name, 'create_time' => $now, 'update_time' => $now];
        if (isset($body['description'])) {
            $tag['description'] = $body['description'];
        }
        if (isset($body['category'])) {
            $tag['category'] = $body['category'];
        }
        $this->state->put('tags', $id, $tag);
        return [201, $tag];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function updateTag(array $params, array $query, array $body): array
    {
        $tag = $this->mustRow('tags', $params['tag_id'], 'Tag');
        if (($query['update_mask'] ?? '') !== '') {
            $body = array_intersect_key($body, array_flip(array_map('trim', explode(',', $query['update_mask']))));
        }
        foreach (['name', 'description', 'category'] as $f) {
            if (array_key_exists($f, $body)) {
                if ($body[$f] === null) {
                    unset($tag[$f]);
                } else {
                    $tag[$f] = $body[$f];
                }
            }
        }
        $tag['update_time'] = $this->now();
        $this->state->put('tags', $params['tag_id'], $tag);
        return [200, $tag];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function deleteTag(array $params, array $query, array $body): array
    {
        $this->mustRow('tags', $params['tag_id'], 'Tag');
        $this->state->remove('tags', $params['tag_id']);
        foreach ($this->state->table('contacts') as $id => $contact) {
            $tags = array_map('strval', (array) ($contact['tag_ids'] ?? []));
            if (in_array($params['tag_id'], $tags, true)) {
                $contact['tag_ids'] = array_values(array_diff($tags, [$params['tag_id']]));
                $this->state->put('contacts', (string) $id, $contact);
            }
        }
        return [204, null];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function getTag(array $params, array $query, array $body): array
    {
        return [200, $this->mustRow('tags', $params['tag_id'], 'Tag')];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listTags(array $params, array $query, array $body): array
    {
        $filter = $this->filterFor('listTags', $query);
        $accessors = [
            'name' => static fn (array $t): ?string => $t['name'] ?? null,
            'description' => static fn (array $t): ?string => $t['description'] ?? null,
            'category_id' => static fn (array $t): ?string => isset($t['category']['id']) ? (string) $t['category']['id'] : null,
            'tag_ids' => static fn (array $t): string => (string) $t['id'],
        ];
        $rows = array_values(array_filter($this->state->table('tags'), static fn (array $t): bool => $filter->matches($t, $accessors)));
        [$items, $token] = $this->page($rows, $query, ['id', 'name', 'create_time', 'update_time'], 'name');
        return [200, self::listBody('tags', $items, $token)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function applyTags(array $params, array $query, array $body): array
    {
        $tagId = $params['tag_id'];
        $this->mustRow('tags', $tagId, 'Tag');
        $results = [];
        foreach ((array) $body['contact_ids'] as $contactId) {
            $contactId = (string) (is_scalar($contactId) ? $contactId : '');
            $contact = $this->state->row('contacts', $contactId);
            if ($contact === null) {
                $results[$contactId] = 'NOT_FOUND';
                continue;
            }
            $tags = array_map('strval', (array) ($contact['tag_ids'] ?? []));
            if (in_array($tagId, $tags, true)) {
                $results[$contactId] = 'DUPLICATE';
                continue;
            }
            $tags[] = $tagId;
            $contact['tag_ids'] = $tags;
            $contact['tag_applied'][$tagId] = $this->now();
            $this->state->put('contacts', $contactId, $contact);
            $results[$contactId] = 'SUCCESS';
        }
        return [200, ['results' => (object) $results]];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function removeTags(array $params, array $query, array $body): array
    {
        $tagId = $params['tag_id'];
        $this->mustRow('tags', $tagId, 'Tag');
        foreach ((array) $body['contact_ids'] as $contactId) {
            $contactId = (string) (is_scalar($contactId) ? $contactId : '');
            $contact = $this->state->row('contacts', $contactId);
            if ($contact === null) {
                continue;
            }
            $contact['tag_ids'] = array_values(array_filter(array_map('strval', (array) ($contact['tag_ids'] ?? [])), static fn (string $t): bool => $t !== $tagId));
            unset($contact['tag_applied'][$tagId]);
            $this->state->put('contacts', $contactId, $contact);
        }
        return [204, null];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listTagsForContact(array $params, array $query, array $body): array
    {
        $contact = $this->mustRow('contacts', $params['contact_id'], 'Contact');
        $rows = [];
        foreach (array_map('strval', (array) ($contact['tag_ids'] ?? [])) as $tagId) {
            $tag = $this->state->row('tags', $tagId);
            if ($tag !== null) {
                $rows[] = ['id' => $tagId, 'name' => $tag['name'], 'applied_time' => (string) ($contact['tag_applied'][$tagId] ?? $contact['update_time']), 'tag' => $tag];
            }
        }
        [$items, $token] = $this->page($rows, $query, ['name', 'create_time', 'update_time', 'applied_time', 'category_id'], 'applied_time');
        $items = array_map(static fn (array $r): array => ['tag' => $r['tag'], 'applied_time' => $r['applied_time']], $items);
        return [200, self::listBody('tags', $items, $token)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listContactsWithTagId(array $params, array $query, array $body): array
    {
        $tagId = $params['tag_id'];
        $this->mustRow('tags', $tagId, 'Tag');
        $rows = [];
        foreach ($this->state->table('contacts') as $contact) {
            if (in_array($tagId, array_map('strval', (array) ($contact['tag_ids'] ?? [])), true)) {
                $row = ['id' => (string) $contact['id'], 'applied_time' => (string) ($contact['tag_applied'][$tagId] ?? $contact['update_time'])];
                foreach (['given_name', 'family_name'] as $f) {
                    if (isset($contact[$f])) {
                        $row[$f] = $contact[$f];
                    }
                }
                if (self::primaryEmail($contact) !== null) {
                    $row['email'] = self::primaryEmail($contact);
                }
                $rows[] = $row;
            }
        }
        [$items, $token] = $this->page($rows, $query, ['given_name', 'family_name', 'email', 'applied_time'], 'applied_time');
        return [200, self::listBody('contacts', $items, $token)];
    }

    // ---------------------------------------------------------------- email opt status

    /**
     * @return array{email: string, opted_in: bool, status: string, create_time: string}
     */
    private function emailStatus(string $email): array
    {
        $key = strtolower($email);
        $row = $this->state->row('email_status', $key);
        if ($row === null) {
            $row = ['email' => $email, 'opted_in' => false, 'status' => 'UNENGAGED_NON_MARKETABLE', 'create_time' => $this->now()];
            $this->state->put('email_status', $key, $row);
        }
        /** @var array{email: string, opted_in: bool, status: string, create_time: string} $row */
        return $row;
    }

    private function knownEmail(string $email): bool
    {
        return $this->state->row('email_status', strtolower($email)) !== null;
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function getEmailAddressStatus(array $params, array $query, array $body): array
    {
        if (!$this->knownEmail($params['email'])) {
            throw new StubException(404, 'Email address ' . $params['email'] . ' not found', 'NOT_FOUND');
        }
        return [200, $this->emailStatus($params['email'])];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function updateEmailAddressOptStatus(array $params, array $query, array $body): array
    {
        if (!$this->knownEmail($params['email'])) {
            throw new StubException(404, 'Email address ' . $params['email'] . ' not found', 'NOT_FOUND');
        }
        $row = $this->emailStatus($params['email']);
        $current = $row['status'];
        $optIn = $body['opted_in'] === true;
        if ($optIn && in_array($current, ['NON_MARKETABLE', 'LOCKDOWN', 'BOUNCE', 'HARD_BOUNCE', 'MANUAL', 'ADMIN', 'SYSTEM', 'LIST_UNSUBSCRIBE', 'FEEDBACK', 'SPAM', 'INVALID'], true)) {
            // Opt-in via API cannot override an explicit opt-out (same rule as XML-RPC APIEmailService.optIn).
            return [200, $row];
        }
        $row['opted_in'] = $optIn;
        $row['status'] = $optIn ? 'SINGLE_OPT_IN' : 'NON_MARKETABLE';
        $this->state->put('email_status', strtolower($params['email']), $row);
        $this->refreshContactEmailFlags($params['email'], $row);
        return [200, $row];
    }

    /**
     * @param array{email: string, opted_in: bool, status: string, create_time: string} $status
     */
    private function refreshContactEmailFlags(string $email, array $status): void
    {
        foreach ($this->state->table('contacts') as $id => $contact) {
            $changed = false;
            foreach ((array) ($contact['email_addresses'] ?? []) as $i => $e) {
                if (is_array($e) && strcasecmp((string) ($e['email'] ?? ''), $email) === 0) {
                    $contact['email_addresses'][$i]['is_opt_in'] = $status['opted_in'];
                    $contact['email_addresses'][$i]['email_opt_status'] = $status['status'];
                    $changed = true;
                }
            }
            if ($changed) {
                $this->state->put('contacts', (string) $id, $contact);
            }
        }
    }

    // ---------------------------------------------------------------- orders, items, payments

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function createOrder(array $params, array $query, array $body): array
    {
        $contact = $this->mustRow('contacts', (string) $body['contact_id'], 'Contact');
        $id = (string) $this->state->nextId('orders');
        $now = $this->now();
        $order = [
            'id' => $id,
            'title' => (string) $body['order_title'],
            'status' => 'DRAFT',
            'contact' => array_filter(['id' => (string) $contact['id'], 'email' => self::primaryEmail($contact), 'given_name' => $contact['given_name'] ?? null, 'family_name' => $contact['family_name'] ?? null], static fn (mixed $v): bool => $v !== null),
            'order_type' => (string) $body['order_type'],
            'source_type' => 'API',
            'creation_time' => $now,
            'modification_time' => $now,
            'order_time' => (string) $body['order_time'],
            'order_items' => [],
            'invoice_id' => $id,
            'invoice_number' => $id,
        ];
        foreach (['notes', 'terms', 'lead_affiliate_id', 'sales_affiliate_id', 'promo_code'] as $f) {
            if (isset($body[$f])) {
                $order[$f] = $body[$f];
            }
        }
        $this->state->put('orders', $id, $order);
        foreach ((array) ($body['order_items'] ?? []) as $item) {
            if (is_array($item)) {
                $this->addItem($id, $item);
            }
        }
        return [201, $this->renderOrder($this->mustRow('orders', $id, 'Order'))];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function addItem(string $orderId, array $item): array
    {
        $order = $this->mustRow('orders', $orderId, 'Order');
        $product = isset($item['product_id']) ? $this->mustRow('products', (string) $item['product_id'], 'Product') : null;
        $priceCents = isset($item['price_per_unit']) && is_numeric($item['price_per_unit'])
            ? (int) round((float) $item['price_per_unit'] * 100)
            : (int) ($product['price']['amount'] ?? 0);
        $id = (string) $this->state->nextId('order_items');
        $row = [
            'id' => $id,
            'name' => (string) ($item['name'] ?? $product['name'] ?? 'Item'),
            'quantity' => (int) $item['quantity'],
            'item_type' => (string) ($item['item_type'] ?? 'PRODUCT'),
            'price_per_unit' => ['amount' => $priceCents, 'currency_code' => 'USD', 'formatted_amount' => self::format($priceCents)],
        ];
        if (isset($item['description'])) {
            $row['description'] = $item['description'];
        }
        if (isset($item['notes'])) {
            $row['notes'] = $item['notes'];
        }
        if ($product !== null) {
            $row['product'] = ['id' => (string) $product['id'], 'name' => (string) $product['name'], 'sku' => (string) ($product['sku'] ?? ''), 'shippable' => (bool) ($product['shippable'] ?? false), 'taxable' => (bool) ($product['taxable'] ?? false)];
        }
        $order['order_items'][] = $row;
        $order['modification_time'] = $this->now();
        $this->state->put('orders', $orderId, $order);
        return $row;
    }

    private static function format(int $cents): string
    {
        return ($cents < 0 ? '-$' : '$') . number_format(abs($cents) / 100, 2, '.', ',');
    }

    /**
     * Totals are derived, never stored, so items and payments always agree.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function renderOrder(array $order): array
    {
        $total = 0;
        foreach ((array) ($order['order_items'] ?? []) as $item) {
            $total += (int) ($item['price_per_unit']['amount'] ?? 0) * (int) ($item['quantity'] ?? 0);
        }
        $paid = 0;
        foreach ($this->state->table('payments') as $payment) {
            if ((string) $payment['order_id'] === (string) $order['id']) {
                $paid += (int) $payment['amount_cents'];
            }
        }
        $money = static fn (int $c): array => ['amount' => $c, 'currency_code' => 'USD', 'formatted_amount' => self::format($c)];
        $order['total'] = $money($total);
        $order['total_paid'] = $money($paid);
        $order['total_due'] = $money(max(0, $total - $paid));
        if ($total > 0 && $paid >= $total) {
            $order['status'] = 'PAID';
        }
        return $order;
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function getOrder(array $params, array $query, array $body): array
    {
        return [200, $this->renderOrder($this->mustRow('orders', $params['order_id'], 'Order'))];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listOrders(array $params, array $query, array $body): array
    {
        $filter = $this->filterFor('listOrders', $query);
        $accessors = [
            'id' => static fn (array $o): string => (string) $o['id'],
            'ids' => static fn (array $o): string => (string) $o['id'],
            'contact_id' => static fn (array $o): string => (string) ($o['contact']['id'] ?? ''),
            'invoice_id' => static fn (array $o): string => (string) ($o['invoice_id'] ?? ''),
            'title' => static fn (array $o): string => (string) ($o['title'] ?? ''),
            'order_type' => static fn (array $o): string => (string) ($o['order_type'] ?? ''),
            'paid' => static fn (array $o): bool => ($o['status'] ?? '') === 'PAID',
            'product_id' => static fn (array $o): array => array_values(array_map(static fn (mixed $i): string => is_array($i) ? (string) ($i['product']['id'] ?? '') : '', (array) ($o['order_items'] ?? []))),
        ];
        $rows = [];
        foreach ($this->state->table('orders') as $order) {
            $rendered = $this->renderOrder($order);
            if ($filter->matches($rendered, $accessors)) {
                $rows[] = $rendered;
            }
        }
        [$items, $token] = $this->page($rows, $query, ['id', 'order_time', 'modification_time']);
        return [200, self::listBody('orders', $items, $token)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function createOrderItem(array $params, array $query, array $body): array
    {
        return [201, $this->addItem($params['order_id'], $body)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function createPaymentForAnOrder(array $params, array $query, array $body): array
    {
        $order = $this->mustRow('orders', $params['order_id'], 'Order');
        $type = $body['payment_method_type'] ?? null;
        if (!isset($body['payment_method_id']) && !in_array($type, ['Credit Card (Manual)', 'Check', 'Cash', 'Money Order', 'Adjustment'], true)) {
            throw new StubException(400, 'payment_method_type must be a configured manual payment type');
        }
        $cents = (int) round((float) $body['payment_amount'] * 100);
        if ($cents <= 0) {
            throw new StubException(400, 'payment_amount must be positive');
        }
        $id = (string) $this->state->nextId('payments');
        $now = $this->now();
        $this->state->put('payments', $id, [
            'id' => $id, 'order_id' => (string) $order['id'], 'amount_cents' => $cents,
            'note' => (string) ($body['notes'] ?? ''), 'pay_time' => (string) ($body['payment_time'] ?? $now), 'type' => (string) ($type ?? 'Credit Card'),
        ]);
        return [201, ['id' => $id, 'invoice_id' => (string) $order['invoice_id'], 'payment_amount' => $cents / 100, 'payment_status_message' => 'APPROVED', 'transaction_id' => $id]];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listOrderPayments(array $params, array $query, array $body): array
    {
        $order = $this->mustRow('orders', $params['order_id'], 'Order');
        $rows = [];
        foreach ($this->state->table('payments') as $p) {
            if ((string) $p['order_id'] === (string) $order['id']) {
                $rows[] = ['id' => (string) $p['id'], 'amount' => ((int) $p['amount_cents']) / 100, 'note' => (string) $p['note'], 'invoice_id' => (string) $order['invoice_id'], 'payment_id' => (string) $p['id'], 'pay_time' => (string) $p['pay_time'], 'pay_status' => 'APPROVED'];
            }
        }
        [$items, $token] = $this->page($rows, $query, ['id', 'pay_time']);
        return [200, self::listBody('invoice_order_payments', $items, $token)];
    }

    // ---------------------------------------------------------------- products, subscriptions

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function createProduct(array $params, array $query, array $body): array
    {
        if ((int) $body['price'] < 0) {
            throw new StubException(400, 'price must be >= 0');
        }
        $id = (string) $this->state->nextId('products');
        $now = $this->now();
        $cents = (int) $body['price'];
        $product = ['id' => $id, 'name' => (string) $body['name'], 'short_description' => (string) $body['short_description'],
            'price' => ['amount' => $cents, 'currency_code' => 'USD', 'formatted_amount' => self::format($cents)],
            'active' => (bool) ($body['active'] ?? true), 'create_time' => $now, 'update_time' => $now];
        $product = self::copyProductFields($product, $body);
        $this->state->put('products', $id, $product);
        return [201, $product];
    }

    private const PRODUCT_SCALARS = ['name', 'short_description', 'active', 'sku', 'description', 'shippable', 'taxable', 'weight', 'subscription_only',
        'storefront_hidden', 'country_taxable', 'state_taxable', 'city_taxable', 'top_html', 'bottom_html', 'is_package', 'needs_digital_delivery', 'delivery_description'];

    /**
     * @param array<string, mixed> $product
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function copyProductFields(array $product, array $body): array
    {
        foreach (self::PRODUCT_SCALARS as $f) {
            if (array_key_exists($f, $body)) {
                $product[$f] = $body[$f];
            }
        }
        return $product;
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function updateProduct(array $params, array $query, array $body): array
    {
        $product = $this->mustRow('products', $params['product_id'], 'Product');
        if (($query['update_mask'] ?? '') !== '') {
            $body = array_intersect_key($body, array_flip(array_map('trim', explode(',', $query['update_mask']))));
        }
        if (array_key_exists('price', $body)) {
            $cents = (int) $body['price'];
            if ($cents < 0) {
                throw new StubException(400, 'price must be >= 0');
            }
            $product['price'] = ['amount' => $cents, 'currency_code' => 'USD', 'formatted_amount' => self::format($cents)];
        }
        if (array_key_exists('inventory_limit', $body)) {
            $product['inventory'] = ['inventory_limit' => (int) $body['inventory_limit']] + (is_array($product['inventory'] ?? null) ? $product['inventory'] : []);
        }
        $product = self::copyProductFields($product, $body);
        $product['update_time'] = $this->now();
        $this->state->put('products', $params['product_id'], $product);
        return [200, $product];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function deleteProduct(array $params, array $query, array $body): array
    {
        $this->mustRow('products', $params['product_id'], 'Product');
        $this->state->remove('products', $params['product_id']);
        return [204, null];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function getProduct(array $params, array $query, array $body): array
    {
        return [200, $this->mustRow('products', $params['product_id'], 'Product')];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listProducts(array $params, array $query, array $body): array
    {
        $filter = $this->filterFor('listProducts', $query);
        $accessors = [
            'name' => static fn (array $p): string => (string) $p['name'],
            'sku' => static fn (array $p): ?string => $p['sku'] ?? null,
            'description' => static fn (array $p): ?string => $p['description'] ?? null,
            'short_description' => static fn (array $p): ?string => $p['short_description'] ?? null,
            'product_id' => static fn (array $p): string => (string) $p['id'],
            'product_ids' => static fn (array $p): string => (string) $p['id'],
        ];
        $rows = array_values(array_filter($this->state->table('products'), static fn (array $p): bool => $filter->matches($p, $accessors)));
        $rows = array_map(static fn (array $p): array => array_intersect_key($p, array_flip(['id', 'name', 'price', 'active', 'description', 'sku', 'shippable', 'weight', 'taxable', 'short_description', 'subscription_only', 'storefront_hidden', 'create_time', 'update_time'])), $rows);
        [$items, $token] = $this->page($rows, $query, ['id', 'name', 'create_time', 'update_time']);
        return [200, self::listBody('products', $items, $token)];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function getSubscription(array $params, array $query, array $body): array
    {
        return [200, $this->mustRow('subscriptions', $params['subscription_id'], 'Subscription')];
    }

    /** @param array<string, string> $params @param array<string, string> $query @param array<string, mixed> $body @return array{int, mixed} */
    private function listSubscriptions(array $params, array $query, array $body): array
    {
        $filter = $this->filterFor('listSubscriptions', $query);
        $accessors = [
            'id' => static fn (array $s): string => (string) $s['id'],
            'ids' => static fn (array $s): string => (string) $s['id'],
            'contact_id' => static fn (array $s): string => (string) ($s['contact_id'] ?? ''),
            'subscription_plan_id' => static fn (array $s): string => (string) ($s['subscription_plan_id'] ?? ''),
            'subscription_plan_ids' => static fn (array $s): string => (string) ($s['subscription_plan_id'] ?? ''),
            'status' => static fn (array $s): string => ($s['active'] ?? false) ? 'Active' : 'Inactive',
            'billing_amount' => static fn (array $s): float => (float) ($s['billing_amount'] ?? 0),
        ];
        $rows = array_values(array_filter($this->state->table('subscriptions'), static fn (array $s): bool => $filter->matches($s, $accessors)));
        [$items, $token] = $this->page($rows, $query, ['id', 'contact_id', 'subscription_plan_id', 'modification_time']);
        return [200, self::listBody('subscriptions', $items, $token)];
    }
}
