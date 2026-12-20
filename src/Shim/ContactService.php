<?php

declare(strict_types=1);

namespace KeapExit\Shim;

use KeapExit\Rest\KeapApiException;
use KeapExit\Shim\Table\ContactTable;

/**
 * Same public API as infusionsoft/php-sdk's Infusionsoft\Api\ContactService (XML-RPC), served from REST v2.
 */
final class ContactService
{
    public function __construct(
        private readonly Context $ctx,
        private readonly ContactTable $contacts,
        private readonly DataService $data,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function add(array $data): int
    {
        return $this->contacts->create($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function addWithDupCheck(array $data, string $dupCheckType): int
    {
        return $this->contacts->createWithDuplicateCheck($data, $dupCheckType);
    }

    /**
     * @param list<string> $selectedFields
     * @return array<string, mixed>
     */
    public function load(int|string $contactId, array $selectedFields): array
    {
        return $this->data->load('Contact', $contactId, $selectedFields);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int|string $contactId, array $data): int
    {
        return $this->contacts->update((int) Value::restId($contactId, 'contactId'), $data);
    }

    /**
     * @param list<string> $selectedFields
     * @return list<array<string, mixed>>
     */
    public function findByEmail(string $email, array $selectedFields): array
    {
        if (trim($email) === '') {
            throw ShimFault::invalidParameter('email is required');
        }
        return $this->data->query('Contact', LegacyQuery::MAX_LIMIT, 0, ['Email' => $email], $selectedFields, 'Id', true);
    }

    public function merge(int|string $contactId, int|string $duplicateContactId): bool
    {
        $keep = Value::restId($contactId, 'contactId');
        $drop = Value::restId($duplicateContactId, 'duplicateContactId');
        if ($keep === $drop) {
            throw ShimFault::invalidParameter('contactId and duplicateContactId must differ');
        }
        try {
            $this->ctx->rest->post('/rest/v2/contacts:merge', ['contact_id' => $keep, 'duplicate_contact_id' => $drop]);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('Contact', $keep . '/' . $drop, $e) : $e;
        }
        return true;
    }

    /**
     * Groups are tags: POST /rest/v2/tags/{tag_id}/contacts:applyTags. Already tagged is still true,
     * like XML-RPC.
     */
    public function addToGroup(int|string $contactId, int|string $groupId): bool
    {
        $contact = Value::restId($contactId, 'contactId');
        $tag = Value::restId($groupId, 'groupId');
        try {
            $response = $this->ctx->rest->post('/rest/v2/tags/' . $tag . '/contacts:applyTags', ['contact_ids' => [$contact]]);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('ContactGroup', $tag, $e) : $e;
        }
        $results = is_array($response['results'] ?? null) ? $response['results'] : [];
        $result = $results[$contact] ?? null;
        if (is_string($result) && str_contains(strtoupper($result), 'NOT_FOUND')) {
            throw ShimFault::recordNotFound('Contact', $contact);
        }
        return true;
    }

    public function removeFromGroup(int|string $contactId, int|string $tagId): bool
    {
        $contact = Value::restId($contactId, 'contactId');
        $tag = Value::restId($tagId, 'tagId');
        if ($this->ctx->find('/rest/v2/contacts/' . $contact, ['fields' => 'id']) === null) {
            throw ShimFault::recordNotFound('Contact', $contact);
        }
        try {
            $this->ctx->rest->post('/rest/v2/tags/' . $tag . '/contacts:removeTags', ['contact_ids' => [$contact]]);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('ContactGroup', $tag, $e) : $e;
        }
        return true;
    }

    public function addToCampaign(int|string $contactId, int|string $campaignId): never
    {
        throw AtlasNotes::unsupported('ContactService.addToCampaign');
    }

    public function removeFromCampaign(int|string $contactId, int|string $followUpSequenceId): never
    {
        throw AtlasNotes::unsupported('ContactService.removeFromCampaign');
    }

    public function pauseCampaign(int|string $contactId, int|string $sequenceId): never
    {
        throw AtlasNotes::unsupported('ContactService.pauseCampaign');
    }

    public function resumeCampaignForContact(int|string $contactId, int|string $seqId): never
    {
        throw AtlasNotes::unsupported('ContactService.resumeCampaignForContact');
    }

    public function getNextCampaignStep(int|string $contactId, int|string $followUpSequenceId): never
    {
        throw AtlasNotes::unsupported('ContactService.getNextCampaignStep');
    }

    public function rescheduleCampaignStep(mixed $contactIds, int|string $sequenceStepId): never
    {
        throw AtlasNotes::unsupported('ContactService.rescheduleCampaignStep');
    }

    public function runActionSequence(int|string $contactId, int|string $actionSetId): never
    {
        throw AtlasNotes::unsupported('ContactService.runActionSequence');
    }

    public function linkContacts(int|string $contactId1, int|string $contactId2, int|string $linkId): never
    {
        throw AtlasNotes::unsupported('ContactService.linkContacts');
    }
}
