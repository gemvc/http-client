<?php

declare(strict_types=1);

namespace Gemvc\Http\Client;

/** HTTP transport result; HTTP error statuses remain valid responses. */
final readonly class HttpResponse
{
    /** @param array<string, list<string>> $headers Lowercase field names, all received values. */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body,
        public float $durationSeconds,
    ) {
        if ($statusCode < 100 || $statusCode > 599) {
            throw new \InvalidArgumentException('Invalid HTTP response status.');
        }
    }

    /** @return list<string> */
    public function headerValues(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    /** An unambiguous single header value, or null when absent. */
    public function header(string $name): ?string
    {
        $values = $this->headerValues($name);
        if (count($values) > 1) {
            throw new \UnexpectedValueException('Multiple values for header: ' . $name);
        }
        return $values[0] ?? null;
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }
}
