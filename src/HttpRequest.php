<?php

declare(strict_types=1);

namespace Gemvc\Http\Client;

use InvalidArgumentException;

/**
 * An isolated HTTP(S) request. Body bytes are transmitted as supplied.
 * Destinations must be selected by trusted application configuration.
 */
final readonly class HttpRequest
{
    /** @var non-empty-string */
    public string $method;

    /** @param array<string, string> $headers */
    public function __construct(
        string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
        public int $maxResponseBytes = 1048576,
        public int $maxHeaderBytes = 65536,
    ) {
        if ($method === '' || preg_match('/\A[A-Z][A-Z0-9!#$%&\x27*+.^_\x60|~-]*\z/D', $method) !== 1) {
            throw new InvalidArgumentException('Use an uppercase HTTP method token.');
        }
        $this->method = $method;
        $parts = parse_url($url);
        if (!is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) === 1
            || str_contains($url, '\\')
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            throw new InvalidArgumentException('Expected an absolute HTTP(S) URL without credentials or fragment.');
        }
        if ($maxResponseBytes < 1 || $maxHeaderBytes < 1) {
            throw new InvalidArgumentException('Response limits must be positive.');
        }
        if (in_array($method, ['CONNECT', 'TRACE'], true)) {
            throw new InvalidArgumentException('Tunneling and TRACE are not supported.');
        }
        if ($body !== null && in_array($method, ['GET', 'HEAD'], true)) {
            throw new InvalidArgumentException('This HTTP method does not accept a body in the request API.');
        }
        $seen = [];
        foreach ($headers as $name => $value) {
            self::validateHeader($name, $value);
            $key = strtolower($name);
            if (isset($seen[$key]) || in_array($key, ['content-length', 'transfer-encoding', 'host'], true)) {
                throw new InvalidArgumentException('Duplicate or transport-managed HTTP header.');
            }
            $seen[$key] = true;
        }
    }

    private static function validateHeader(mixed $name, mixed $value): void
    {
        if (!is_string($name) || !is_string($value)
            || preg_match('/\A[A-Za-z0-9!#$%&\x27*+.^_\x60|~-]+\z/D', $name) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $value) === 1
        ) {
            throw new InvalidArgumentException('Invalid HTTP header.');
        }
    }

    /**
     * @param array<string, string> $headers
     * @throws \JsonException
     */
    public static function json(
        string $method,
        string $url,
        mixed $value,
        array $headers = [],
        int $maxResponseBytes = 1048576,
        int $maxHeaderBytes = 65536,
    ): self {
        foreach ($headers as $name => $headerValue) {
            self::validateHeader($name, $headerValue);
            if (strtolower($name) === 'content-type') {
                throw new InvalidArgumentException('The JSON request factory sets Content-Type.');
            }
        }
        $headers['Content-Type'] = 'application/json';
        return new self(
            $method,
            $url,
            $headers,
            json_encode($value, JSON_THROW_ON_ERROR),
            $maxResponseBytes,
            $maxHeaderBytes,
        );
    }
}
