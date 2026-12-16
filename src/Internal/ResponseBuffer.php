<?php

declare(strict_types=1);

namespace Gemvc\Http\Client\Internal;

use Gemvc\Http\Client\Exception\HttpClientException;
use Gemvc\Http\Client\Exception\ResponseLimitException;
use Gemvc\Http\Client\HttpRequest;
use Gemvc\Http\Client\HttpResponse;

/** @internal Shared incremental receive state for both cURL transports. */
final class ResponseBuffer
{
    /** @var array<string, list<string>> */
    private array $headers = [];
    private string $body = '';
    private int $headerBytes = 0;
    private ?string $limitExceeded = null;
    private bool $malformedHeader = false;
    private bool $inHeaders = false;
    private float $start;

    public function __construct(private readonly HttpRequest $request)
    {
        $this->start = (float) hrtime(true);
    }

    public function receiveHeader(\CurlHandle $handle, string $line): int
    {
        $length = strlen($line);
        if ($length > $this->request->maxHeaderBytes - $this->headerBytes) {
            $this->limitExceeded = 'headers';
            return 0;
        }
        $this->headerBytes += $length;
        $value = rtrim($line, "\r\n");
        if (str_starts_with($value, 'HTTP/')) {
            // cURL emits a status line for every response block, including 1xx.
            $this->headers = [];
            $this->inHeaders = true;
            return $length;
        }
        if ($value === '') {
            $this->inHeaders = false;
            return $length;
        }
        $separator = strpos($value, ':');
        if ($separator === false) {
            $this->malformedHeader = true;
            return 0;
        }
        $name = strtolower(substr($value, 0, $separator));
        $fieldValue = trim(substr($value, $separator + 1), " \t");
        if (preg_match('/\A[a-z0-9!#$%&\x27*+.^_\x60|~-]+\z/D', $name) !== 1
            || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $fieldValue) === 1) {
            $this->malformedHeader = true;
            return 0;
        }
        // Trailers count against the limit, but must never become response headers.
        if ($this->inHeaders) {
            $this->headers[$name][] = $fieldValue;
        }
        return $length;
    }

    public function receiveBody(\CurlHandle $handle, string $chunk): int
    {
        $length = strlen($chunk);
        if ($length > $this->request->maxResponseBytes - strlen($this->body)) {
            $this->limitExceeded = 'body';
            return 0;
        }
        $this->body .= $chunk;
        return $length;
    }

    public function assertValid(int $status, int $errorCode): void
    {
        if ($this->limitExceeded !== null) {
            throw new ResponseLimitException(
                $this->limitExceeded,
                $this->limitExceeded === 'headers' ? $this->request->maxHeaderBytes : $this->request->maxResponseBytes,
                $this->request->url,
                $status,
                $errorCode,
            );
        }
        if ($this->malformedHeader) {
            throw new HttpClientException('Malformed HTTP response header.', 0, null, $this->request->url, $status, $errorCode);
        }
    }

    public function response(int $status): HttpResponse
    {
        return new HttpResponse($status, $this->headers, $this->body, (hrtime(true) - $this->start) / 1e9);
    }
}
