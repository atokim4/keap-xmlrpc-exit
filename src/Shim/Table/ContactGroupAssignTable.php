<?php

declare(strict_types=1);

namespace KeapExit\Shim\Table;

use KeapExit\Shim\ShimFault;
use KeapExit\Shim\Value;

/**
 * ContactGroupAssign (contact <-> tag, read-only view) from REST v2:
 *   ContactId given  -> GET /contacts/{id}/tags          (one call per page)
 *   GroupId given    -> GET /tags/{id}/contacts          (one call per page)
 *   neither          -> walk /contacts reading tag_ids (bounded by maxScan) + tag names
 * Writes go through ContactService.addToGroup/removeFromGroup, as in XML-RPC.
 */
final class ContactGroupAssignTable extends AbstractTable
{
    public function name(): string
    {
        return 'ContactGroupAssign';
    }

    public function load(int $id): ?array
    {
        throw ShimFault::noRestEquivalent('ContactGroupAssign', 'Id', 'assignments have no id in REST v2; query by ContactId or GroupId');
    }

    public function scan(array $queryData): iterable
    {
        $contactId = self::exactId($queryData['ContactId'] ?? null);
        $groupId = self::exactId($queryData['GroupId'] ?? null);
        if ($contactId !== null) {
            if ($this->ctx->find('/rest/v2/contacts/' . $contactId, ['fields' => 'id']) === null) {
                return;
            }
            foreach ($this->ctx->each('listTagsForContact', '/rest/v2/contacts/' . $contactId . '/tags') as $applied) {
                $tag = is_array($applied['tag'] ?? null) ? $applied['tag'] : [];
                yield [
                    'ContactId' => $contactId,
                    'GroupId' => Value::id($tag['id'] ?? null),
                    'ContactGroup' => is_string($tag['name'] ?? null) ? $tag['name'] : null,
                    'DateCreated' => Value::date($applied['applied_time'] ?? null),
                ];
            }
            return;
        }
        if ($groupId !== null) {
            $tag = $this->ctx->find('/rest/v2/tags/' . $groupId);
            if ($tag === null) {
                return;
            }
            foreach ($this->ctx->each('listContactsWithTagId', '/rest/v2/tags/' . $groupId . '/contacts') as $contact) {
                yield [
                    'ContactId' => Value::id($contact['id'] ?? null),
                    'GroupId' => $groupId,
                    'ContactGroup' => is_string($tag['name'] ?? null) ? $tag['name'] : null,
                    'DateCreated' => Value::date($contact['applied_time'] ?? null),
                ];
            }
            return;
        }
        $names = [];
        foreach ($this->ctx->each('listTags', '/rest/v2/tags') as $tag) {
            $names[(int) Value::id($tag['id'] ?? null)] = is_string($tag['name'] ?? null) ? $tag['name'] : null;
        }
        foreach ($this->ctx->each('listContacts', '/rest/v2/contacts', ['fields' => 'id,tag_ids']) as $contact) {
            foreach (is_array($contact['tag_ids'] ?? null) ? $contact['tag_ids'] : [] as $tagId) {
                $tagId = Value::id($tagId);
                // applied time is only exposed by the per-contact/per-tag listings
                yield ['ContactId' => Value::id($contact['id'] ?? null), 'GroupId' => $tagId, 'ContactGroup' => $names[(int) $tagId] ?? null, 'DateCreated' => null];
            }
        }
    }

    private static function exactId(mixed $value): ?int
    {
        return Value::id($value);
    }
}
