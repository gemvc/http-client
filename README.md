![gemvc_let](https://github.com/user-attachments/assets/9525e293-6247-4d95-b169-73bb0e24a64d)
# gemvc/http-client
**Multi-Environment PHP HTTP Client Package**  
Synchronous and Asynchronous API Calls for Apache, Nginx, and Swoole

Part of [Gemvc , a lightweight PHP Framework for microservices](https://gemvc.de) 

## Overview

A framework-independent HTTP client package providing both synchronous and asynchronous API call capabilities. Select the appropriate implementation for your runtime: synchronous or concurrent cURL, or native Swoole/OpenSwoole coroutines.

## Features

- ✅ **Synchronous API calls** with retry logic and SSL support
- ✅ **Asynchronous concurrent requests** with configurable concurrency
- ✅ **Enhanced error handling** with exception storage and classification
- ✅ **Environment-aware execution** - optimized for each runtime (Native Coroutines for Swoole)
- ✅ **Framework-independent** - use in any PHP project
- ✅ **Backward compatible** with GEMVC framework

## Installation

```bash
composer require gemvc/http-client
```

## Requirements

- PHP 8.2 or higher
- cURL extension for HttpClient and AsyncHttpClient (typed and legacy).
- Swoole or OpenSwoole extension for native coroutine execution (optional; no cURL required for that class).

## Quick Start

### Synchronous Client

```php
use Gemvc\Http\Client\HttpClient;

$client = new HttpClient();
$client->setTimeouts(10, 30)
       ->setRetries(3, 200, [500, 502, 503]);

$response = $client->get('https://api.example.com/users', ['page' => 1]);
$data = $client->post('https://api.example.com/users', ['name' => 'John']);

// Error handling (exceptions enabled by default)
try {
    $response = $client->get('https://api.example.com/data');
} catch (\Gemvc\Http\Client\Exception\NetworkException $e) {
    echo "Network error: {$e->getMessage()}\n";
    if ($e->isDnsError()) {
        echo "DNS resolution failed\n";
    }
}

// Or use error storage (disable exceptions)
$client->throwExceptions(false);
$response = $client->get('https://api.example.com/data');
if ($client->hasErrors()) {
    $error = $client->getLastError();
    echo "Error: {$error->getMessage()}\n";
}
```

### Isolated, bounded request/response API (1.3)

The additive synchronous API preserves the existing get/post/put methods. It keeps request-specific state separate from legacy public fields.

```php
use Gemvc\Http\Client\HttpClient;
use Gemvc\Http\Client\HttpRequest;

$client = (new HttpClient())->setTimeouts(5, 15);
$request = HttpRequest::json(
    'PATCH',
    'https://api.example.com/items/42',
    ['name' => 'Updated'],
    ['Accept' => 'application/json']
);
$response = $client->send($request);

$status = $response->statusCode;
$contentType = $response->header('Content-Type');
$body = $response->body;
```

- Response headers are case-insensitive, preserve repeated values, and are not guessed. Use headerValues() for repeated fields; header() rejects ambiguity.
- HTTP 4xx/5xx are returned as responses. Transport errors and response limits throw typed exceptions.
- Default body and header limits are 1 MiB and 64 KiB respectively, enforced during network receipt. They can be configured per request.
- When legacy timeout settings are zero, the new API uses finite 10-second connect and 30-second per-transfer timeouts. Zero configured retries remains the default; configured retries apply only to GET, HEAD and OPTIONS.
- Requests accept explicit HTTP(S) URLs, reject URL credentials/fragments and transport-managed framing headers, and do not follow redirects. The application still owns destination allowlisting, SSRF policy, credential handling and TLS configuration.
- The same limits and response semantics apply to the typed cURL batch API below. HTTP trailers are not promoted to ordinary response headers. Legacy public fields, queues and error storage are not changed by typed methods. Streaming to files and native typed coroutine parity are future work.
- ext-curl is needed for the cURL implementations; no Guzzle or Message Engine dependency is introduced.

### Typed concurrent cURL batch API (1.3)

```php
use Gemvc\Http\Client\AsyncHttpClient;
use Gemvc\Http\Client\HttpRequest;
use Gemvc\Http\Client\Exception\HttpClientException;

$client = (new AsyncHttpClient())->setMaxConcurrency(4)->setTimeouts(5, 15);
$results = $client->sendAll([
    'profile' => new HttpRequest('GET', 'https://api.example.com/profile'),
    'orders' => new HttpRequest('GET', 'https://api.example.com/orders'),
]);

foreach ($results as $key => $result) {
    if ($result instanceof HttpClientException) {
        // Transport failure for this individual request.
        continue;
    }
    // A real HTTP response, including 4xx/5xx.
    echo $result->statusCode;
}
```

`HttpBatchClientInterface` enables dependency injection. Results retain input keys and order; individual failed requests do not discard successful responses. Configured retries apply only to safe methods. Concurrent batches wait for their results; this is not fire-and-forget or native coroutine execution. Limit both the number of requests and each response size because results remain in memory.

### Asynchronous Client (legacy)

```php
use Gemvc\Http\Client\AsyncHttpClient;

$async = new AsyncHttpClient();
$async->setMaxConcurrency(5)
      ->setTimeouts(10, 30);

$async->addGet('users', 'https://api.example.com/users', ['page' => 1])
      ->addGet('posts', 'https://api.example.com/posts', ['limit' => 10])
      ->addPost('create', 'https://api.example.com/create', ['name' => 'Test']);

$results = $async->executeAll();

foreach ($results as $requestId => $result) {
    if ($result['success']) {
        echo "Request {$requestId}: {$result['body']}\n";
    }
}
```

### Fire-and-Forget (legacy, runtime-dependent)

```php
use Gemvc\Http\Client\AsyncHttpClient;

// Perfect for APM logging, analytics, or background tasks
$apm = new AsyncHttpClient();
$apm->setTimeouts(2, 5)
    ->addPost('apm-log', 'https://apm.example.com/log', [
        'endpoint' => '/api/User/list',
        'duration' => 0.123,
        'status' => 200
    ])
    ->fireAndForget(); // Best effort; PHP-FPM can finish the client response before processing the queue.
```

## Environment-Specific Implementations

The package provides environment-specific implementations:

- **HttpClient** - Apache/Nginx synchronous implementation
- **AsyncHttpClient** - Apache/Nginx asynchronous implementation
- **SwooleHttpClient** - Native Swoole/OpenSwoole implementation using coroutines (no cURL dependency; legacy buffered results)

## API Reference

### HttpClient Methods

```php
// HTTP Methods
get(string $url, array $queryParams = []): string|false
post(string $url, array $data = []): string|false
put(string $url, array $data = []): string|false
postForm(string $url, array $fields = []): string|false
postMultipart(string $url, array $fields = [], array $files = []): string|false
postRaw(string $url, string $body, string $contentType): string|false

// Configuration
setTimeouts(int $connectTimeout, int $timeout): self
setSsl(?string $cert, ?string $key, ?string $ca = null, bool $verifyPeer = true, int $verifyHost = 2): self
setRetries(int $maxRetries, int $retryDelayMs = 200, array $retryOnHttpCodes = []): self
retryOnNetworkError(bool $retry): self
setUserAgent(string $userAgent): self
throwExceptions(bool $throw): self

// Error Handling
clearErrors(): self
hasErrors(): bool
getErrors(): array<HttpClientException>
getLastError(): ?HttpClientException
```

### AsyncHttpClient Methods

```php
// Request Building
addGet(string $requestId, string $url, array $queryParams = [], array $headers = []): self
addPost(string $requestId, string $url, array $data = [], array $headers = []): self
addPut(string $requestId, string $url, array $data = [], array $headers = []): self
addPostForm(string $requestId, string $url, array $fields = [], array $headers = []): self
addPostMultipart(string $requestId, string $url, array $fields = [], array $files = [], array $headers = []): self
addPostRaw(string $requestId, string $url, string $body, string $contentType, array $headers = []): self

// Execution
executeAll(): array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float, exception: HttpClientException|null, exception_type: string|null}>
fireAndForget(): bool
waitForAll(): array

// Configuration
setMaxConcurrency(int $max): self
setTimeouts(int $connectTimeout, int $timeout): self
setSsl(?string $cert, ?string $key, ?string $ca = null, bool $verifyPeer = true, int $verifyHost = 2): self
setUserAgent(string $userAgent): self
onResponse(string $requestId, callable $callback): self
clearQueue(): self
getQueueSize(): int

// Error Handling
clearErrors(): self
hasErrors(): bool
getErrors(): array<HttpClientException>
getLastError(): ?HttpClientException
```

### Native coroutine execution

`SwooleHttpClient::executeAll()` waits for every queued request, in bounded batches, using an existing coroutine or a CLI scheduler. `fireAndForget()` returns whether the queue was accepted, not whether the requests succeeded; use callbacks for results. Real Swoole/OpenSwoole extensions are required for native execution. Configured retries apply only to GET, HEAD and OPTIONS, and zero timeouts resolve to finite defaults. Native legacy responses are buffered and do not implement the bounded typed `send()` API.

## Framework Integration (GEMVC)

In GEMVC framework, the package is automatically used via wrapper classes:

```php
// Framework automatically selects implementation based on environment
$api = new \Gemvc\Http\ApiCall(); // Uses package internally
$api->get('https://api.example.com/data');
```

The framework provides:
- Environment detection via `WebserverDetector`
- Seamless integration with existing `ApiCall` and `AsyncApiCall` classes
- Existing legacy method signatures remain; native queue completion and retry behavior have been hardened.

## Error Handling

The package provides comprehensive error handling with automatic exception classification:

### Exception Types

- **`HttpClientException`** - Base exception for all HTTP client errors
- **`NetworkException`** - Network-related errors (DNS, connection, SSL, etc.)
- **`TimeoutException`** - Request timeout errors (connection or total timeout)

### Error Storage

All exceptions are automatically stored in the `$errors` array property, allowing you to inspect errors without try-catch blocks:

```php
$client = new HttpClient();
$client->throwExceptions(false); // Store errors instead of throwing

$response = $client->get('https://api.example.com/data');

if ($client->hasErrors()) {
    $error = $client->getLastError();
    // Access error details: $error->getUrl(), $error->getHttpCode(), etc.
}
```

### Network Error Classification

Network errors are automatically classified by type:

```php
try {
    $client->get('https://api.example.com/data');
} catch (NetworkException $e) {
    if ($e->isDnsError()) {
        // DNS resolution failed
    } elseif ($e->isSslError()) {
        // SSL/TLS handshake failed
    } elseif ($e->isConnectionError()) {
        // Connection failed
    }
    
    // Get error type description
    echo $e->getErrorTypeDescription();
}
```

## Testing

```bash
composer test
```

Run static analysis with `composer phpstan`. CI tests PHP 8.2–8.5, native Swoole/OpenSwoole on PHP 8.3, the release archive and cURL TLS certificate verification.

## License

MIT License - See LICENSE file for details

## Contributing

Contributions welcome! Please follow:
- PSR-12 coding standards
- PHPStan Level 9 type safety
- Comprehensive test coverage

---
[GemVC , Lightweight PHP Framework Built for Microservices](https://www.gemvc.de) 
Made with ❤️ by Ali Khorsandfard
