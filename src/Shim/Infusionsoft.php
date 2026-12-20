<?php

declare(strict_types=1);

namespace KeapExit\Shim;

use KeapExit\Http\CurlTransport;
use KeapExit\Http\Transport;
use KeapExit\Rest\Credentials;
use KeapExit\Rest\RestClient;

/**
 * Drop-in for the XML-RPC half of infusionsoft/php-sdk:
 *
 *   $infusionsoft = new \Infusionsoft\Infusionsoft([...]);          // before
 *   $infusionsoft = KeapExit\Shim\Infusionsoft::withToken($pat);    // after
 *
 *   $infusionsoft->contacts('xml')->add([...]);  $infusionsoft->data()->query(...);  $infusionsoft->emails('xml')->optIn(...)
 *
 * Every call runs on Keap REST v2. Methods REST v2 cannot express raise ShimFault
 * ([NoRestEquivalent] / [NotMapped]) instead of guessing.
 */
final class Infusionsoft
{
    private readonly TableRegistry $tables;

    private ?DataService $data = null;

    public function __construct(private readonly Context $ctx)
    {
        $this->tables = new TableRegistry($ctx);
    }

    /**
     * Personal Access Token, Service Account Key or OAuth access token.
     */
    public static function withToken(string $token, string $baseUrl = 'https://api.keap.com/crm', ?Transport $transport = null): self
    {
        // PAT/SAK (KeapAK-...) and OAuth access tokens are both sent as Bearer; serviceKey() also
        // refuses a legacy 32-hex XML-RPC API key with an explanation.
        $credentials = Credentials::serviceKey($token);
        return new self(new Context(new RestClient($transport ?? new CurlTransport(), $credentials, $baseUrl)));
    }

    public static function withCredentials(Credentials $credentials, string $baseUrl = 'https://api.keap.com/crm', ?Transport $transport = null): self
    {
        return new self(new Context(new RestClient($transport ?? new CurlTransport(), $credentials, $baseUrl)));
    }

    public function contacts(string $api = 'xml'): ContactService
    {
        self::xmlOnly($api, 'contacts');
        return new ContactService($this->ctx, $this->tables->contacts(), $this->data());
    }

    public function data(): DataService
    {
        return $this->data ??= new DataService($this->ctx, $this->tables);
    }

    public function emails(string $api = 'xml'): EmailService
    {
        self::xmlOnly($api, 'emails');
        return new EmailService($this->ctx);
    }

    public function context(): Context
    {
        return $this->ctx;
    }

    /**
     * Non-fatal notes from the last calls (deprecated REST fields used, ...).
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->ctx->warnings();
    }

    private static function xmlOnly(string $api, string $service): void
    {
        if ($api !== 'xml') {
            throw new \InvalidArgumentException($service . '(\'' . $api . '\'): this shim replaces the XML-RPC services only; infusionsoft/php-sdk\'s REST v1 services are a separate migration');
        }
    }
}
