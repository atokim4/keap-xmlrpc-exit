<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Rest\KeapApiException;
use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * ContactGroup (legacy "groups" = tags) <-> /rest/v2/tags.
 */
final class ContactGroupTable extends AbstractTable
{
    public function name(): string
    {
        return 'ContactGroup';
    }

    public function load(int $id): ?array
    {
        $tag = $this->ctx->find('/rest/v2/tags/' . $id);
        return $tag === null ? null : self::toLegacy($tag);
    }

    public function scan(array $queryData): iterable
    {
        $filter = Pushdown::join([
            isset($queryData['GroupName']) ? Pushdown::clause('name', $queryData['GroupName'], prefix: true) : null,
            isset($queryData['GroupCategoryId']) ? Pushdown::clause('category_id', $queryData['GroupCategoryId']) : null,
            isset($queryData['Id']) ? Pushdown::clause('tag_ids', $queryData['Id']) : null,
        ]);
        foreach ($this->ctx->each('listTags', '/rest/v2/tags', $filter === null ? [] : ['filter' => $filter]) as $tag) {
            yield self::toLegacy($tag);
        }
    }

    public function create(array $values): int
    {
        $this->checkFields($values);
        $this->rejectFields($values, ['Id' => 'read-only in REST v2']);
        $body = $this->toRest($values);
        if (!is_string($body['name'] ?? null) || trim($body['name']) === '') {
            throw ShimFault::invalidParameter('ContactGroup.GroupName is required');
        }
        $tag = $this->ctx->rest->post('/rest/v2/tags', $body);
        return (int) Value::id($tag['id'] ?? null);
    }

    public function update(int $id, array $values): int
    {
        $this->checkFields($values);
        $this->rejectFields($values, ['Id' => 'read-only in REST v2']);
        $body = $this->toRest($values);
        try {
            $this->ctx->rest->patch('/rest/v2/tags/' . $id, $body, ['update_mask' => implode(',', array_keys($body))]);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('ContactGroup', $id, $e) : $e;
        }
        return $id;
    }

    public function delete(int $id): bool
    {
        try {
            $this->ctx->rest->delete('/rest/v2/tags/' . $id);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('ContactGroup', $id, $e) : $e;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function toRest(array $values): array
    {
        $body = [];
        if (array_key_exists('GroupName', $values)) {
            $body['name'] = Value::string($values['GroupName']);
        }
        if (array_key_exists('GroupDescription', $values)) {
            $body['description'] = Value::string($values['GroupDescription']);
        }
        if (array_key_exists('GroupCategoryId', $values)) {
            $body['category'] = Value::isEmpty($values['GroupCategoryId']) ? null : ['id' => Value::restId($values['GroupCategoryId'], 'GroupCategoryId')];
        }
        return $body;
    }

    /**
     * @param array<mixed> $tag
     * @return array<string, mixed>
     */
    public static function toLegacy(array $tag): array
    {
        $category = is_array($tag['category'] ?? null) ? $tag['category'] : [];
        return [
            'Id' => Value::id($tag['id'] ?? null),
            'GroupName' => is_string($tag['name'] ?? null) ? $tag['name'] : null,
            'GroupDescription' => is_string($tag['description'] ?? null) ? $tag['description'] : null,
            'GroupCategoryId' => Value::id($category['id'] ?? null),
        ];
    }
}
