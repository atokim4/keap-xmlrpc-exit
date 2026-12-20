<?php

declare(strict_types=1);

namespace KeapExit\Http;

final class Request
{
    /**
     * @param non-empty-string      $method
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly ?string $body = null,
    ) {
        if (preg_match('/^[A-Z]+$/', $method) !== 1) {
            throw new \InvalidArgumentException('HTTP method must be upper-case letters, got "' . $method . '"');
        }
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;
        return new self($this->method, $this->url, $headers, $this->body);
    }
}
