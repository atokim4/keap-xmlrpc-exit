<?php

declare(strict_types=1);

namespace KeapExit\Http;

interface Transport
{
    /**
     * @throws TransportException when no HTTP response was received
     */
    public function send(Request $request): Response;
}
