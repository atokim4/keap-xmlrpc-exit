<?php

declare(strict_types=1);

namespace KeapExit\Tests\Support;

use KeapExit\Http\Request;
use KeapExit\Http\Response;
use KeapExit\Http\Transport;

final class ScriptedTransport implements Transport
{
    /** @var list<Request> */
    public array $requests = [];

    /** @param list<Response> $responses */
    public function __construct(private array $responses)
    {
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $next = array_shift($this->responses);
        if ($next === null) {
            throw new \LogicException('No scripted response left for ' . $request->method . ' ' . $request->url);
        }
        return $next;
    }
}
