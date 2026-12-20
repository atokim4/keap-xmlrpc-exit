<?php

declare(strict_types=1);

namespace KeapExit\Rest;

/**
 * How REST v2 calls are authorised.
 *
 * - OAuth2 access token: "Authorization: Bearer <token>".
 * - Personal Access Token / Service Account Key: Keap's REST v2 PAT/SAK page shows
 *   "Authorization: Bearer", while older v1 docs use "X-Keap-API-Key". Both are supported.
 *
 * Legacy XML-RPC "API keys" (the encrypted key passed as the first XML-RPC argument)
 * are not REST credentials and are rejected on purpose.
 */
final class Credentials
{
    private function __construct(
        private readonly string $headerName,
        private readonly string $headerValue,
    ) {
    }

    public static function accessToken(string $token): self
    {
        return new self('Authorization', 'Bearer ' . self::nonEmpty($token));
    }

    public static function serviceKey(string $key, bool $useLegacyHeader = false): self
    {
        $key = self::nonEmpty($key);
        if (preg_match('/^[0-9a-f]{32}$/i', $key) === 1) {
            throw new \InvalidArgumentException(
                'This looks like a legacy 32-hex XML-RPC API key. REST v2 needs an OAuth2 token or a Personal Access Token / Service Account Key (KeapAK-...).'
            );
        }
        return $useLegacyHeader ? new self('X-Keap-API-Key', $key) : new self('Authorization', 'Bearer ' . $key);
    }

    /**
     * @return array{string, string}
     */
    public function header(): array
    {
        return [$this->headerName, $this->headerValue];
    }

    private static function nonEmpty(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new \InvalidArgumentException('Credential must not be empty');
        }
        return $value;
    }
}
