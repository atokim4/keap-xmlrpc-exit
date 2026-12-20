<?php

declare(strict_types=1);

namespace KeapExit\Shim;

use KeapExit\Rest\KeapApiException;

/**
 * Opt-in part of infusionsoft/php-sdk's Infusionsoft\Api\APIEmailService, on
 * /rest/v2/emailAddresses/{email}/status.
 *
 * Legacy rule kept: optIn() does not override an opt-out and returns false instead. REST v2 only
 * knows addresses that exist on a contact, so optIn/optOut/getOptStatus on an unknown address
 * raise RecordNotFound (XML-RPC answered those without a contact).
 */
final class EmailService
{
    /** Statuses an API opt-in must not override. */
    public const OPTED_OUT = ['NON_MARKETABLE', 'LOCKDOWN', 'BOUNCE', 'HARD_BOUNCE', 'MANUAL', 'ADMIN', 'SYSTEM', 'LIST_UNSUBSCRIBE', 'FEEDBACK', 'SPAM', 'INVALID', 'DEACTIVATED'];

    public function __construct(private readonly Context $ctx)
    {
    }

    public function optIn(string $email, string $optInReason): bool
    {
        $status = $this->status($email);
        if (in_array($status['status'] ?? null, self::OPTED_OUT, true)) {
            return false;
        }
        $this->patch($email, true, $optInReason);
        return true;
    }

    public function optOut(string $email, string $optOutReason): bool
    {
        $this->status($email);
        $this->patch($email, false, $optOutReason);
        return true;
    }

    /**
     * 1 when REST v2 reports opted_in, else 0. The REST status enum (17 values) is available
     * from status() for code that needs more than the legacy integer.
     */
    public function getOptStatus(string $email): int
    {
        return ($this->status($email)['opted_in'] ?? false) === true ? 1 : 0;
    }

    /**
     * @return array<mixed>
     */
    public function status(string $email): array
    {
        $email = trim($email);
        if ($email === '' || !str_contains($email, '@')) {
            throw ShimFault::invalidParameter('Invalid email address');
        }
        $status = $this->ctx->find('/rest/v2/emailAddresses/' . rawurlencode($email) . '/status');
        if ($status === null) {
            throw ShimFault::recordNotFound('EmailAddress', $email);
        }
        return $status;
    }

    private function patch(string $email, bool $optedIn, string $reason): void
    {
        try {
            $this->ctx->rest->patch('/rest/v2/emailAddresses/' . rawurlencode(trim($email)) . '/status', ['opted_in' => $optedIn, 'reason' => $reason]);
        } catch (KeapApiException $e) {
            throw $e->status === 404 ? ShimFault::recordNotFound('EmailAddress', $email, $e) : $e;
        }
    }

    public function sendEmail(mixed ...$args): never
    {
        throw AtlasNotes::unsupported('APIEmailService.sendEmail');
    }

    public function sendTemplate(mixed ...$args): never
    {
        throw AtlasNotes::unsupported('APIEmailService.sendTemplate');
    }

    public function attachEmail(mixed ...$args): never
    {
        throw AtlasNotes::unsupported('APIEmailService.attachEmail');
    }
}
