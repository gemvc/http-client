# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased] - 1.3.0

### Added
- Add isolated `HttpRequest`, `HttpResponse` and `HttpClientInterface` with a bounded synchronous `send()` method.
- Retain real response headers and duplicate values; enforce incremental body and header byte limits.
- Add finite defaults and method-aware retry behavior to the new API without changing legacy caller state.
- Add local HTTP fixture tests for methods, binary bodies, response headers, limits, retries and redirects.

### Fixed
- Read completed cURL Multi responses via `curl_multi_getcontent()` with the completion result instead of executing a transfer again.
- Remove redundant Reflection setAccessible calls from tests for PHP 8.5.
- Expand CI to PHP 8.2–8.5, PHPStan level 9 and Node.js 24 checkout/cache actions.

### Release preparation
- Add `HttpBatchClientInterface` and isolated `AsyncHttpClient::sendAll()`, preserving keyed per-request outcomes and safe-method retries.
- Share incremental receive limits between typed cURL transports; exclude HTTP trailers from ordinary response headers.
- Verify genuine concurrent transfers, mixed success/failure, raw bodies, retries, TLS trust and hostname verification, and runtime-only distribution contents.
- Clarify optional native extensions, add Composer test and PHPStan scripts, and exclude diagnostic artifacts from distributions.

### Native runtime
- Wait for all native requests using bounded coroutine batches and completion channels; handle failed coroutine creation and callbacks.
- Run queue execution inside an existing coroutine or a CLI scheduler. Report missing native extensions explicitly; keep native legacy response arrays.
- Apply retries only to GET, HEAD and OPTIONS; resolve zero timeouts to finite defaults. Preserve existing query strings and case-insensitive header lookup.
- Remove the temporary Swoole PHPStan baseline and add real Swoole/OpenSwoole fixture jobs.
- Native legacy responses are buffered; the bounded typed synchronous and batch APIs remain cURL-only until equivalent streaming limits are implemented.

## [1.2.2] - 2026-12-05

### Fixed
- Release synchronous `HttpClient` cURL handles without calling `curl_close()`, which is deprecated in PHP 8.5 and has been a no-op since PHP 8.0.
- Add a network-independent regression test covering successful and failed transfers without deprecation warnings.

## [1.2.1] - 2026-01-26

### Fixed
- Fixed `curl_close()` deprecation warning in `AsyncHttpClient` for PHP 8.2+ compatibility (handles are now auto-cleaned when out of scope)
- Fixed user agent strings: Changed from `gemserver`/`gemserver-async` to `gemvc-http-client`/`gemvc-http-client-async` for consistency
- Fixed `SwooleHttpClient` to support both Swoole and OpenSwoole extensions with automatic detection and proper fallback handling
- Improved error handling in `SwooleHttpClient` coroutine creation with try-catch blocks and fallback to synchronous execution

## [1.2.0] - 2026-01-21

### Added
- **Native Swoole Support**: `SwooleHttpClient` now uses native `Swoole\Coroutine\Http\Client` instead of cURL for true non-blocking performance
- `CurlClientTrait` to encapsulate shared cURL logic, decoupling it from the abstract base class
- Swoole Stubs for static analysis and testing on non-Swoole environments (Windows/macOS without ext)

### Changed
- Refactored `AbstractHttpClient` to be a pure configuration and state container (cURL logic moved to trait)
- `SwooleHttpClient` no longer depends on cURL; fully native implementation
- `fireAndForget()` in Swoole client now uses `Swoole\Coroutine::create()` (alias `go()`) for genuine background execution
- Updated `IHttpClient` and `AbstractHttpClient` fluent setters to return `static` for better type covariance

### Fixed
- PHPStan Level 9 compliance (fixed generic array types, return types, and missing classes via stubs)
- Resolved strict type issues in `executeSingleRequest`
- Fixed covariance return type errors in inheritance chain
- Enabled unit tests to pass on Windows by mocking Swoole classes when extension is missing

## [1.1.0] - 2026-01-18

### Added
- `AbstractHttpClient` base class to centralize common properties and methods across all HTTP client implementations
- Enhanced error handling with `$errors` array property for storing exceptions without requiring try-catch blocks
- Error management methods: `clearErrors()`, `hasErrors()`, `getErrors()`, `getLastError()`
- `throwExceptions(bool $throw)` method in `HttpClient` to control exception throwing behavior
- Network error type classification in `NetworkException` with constants: `TYPE_DNS_ERROR`, `TYPE_CONNECTION_ERROR`, `TYPE_SSL_ERROR`, `TYPE_RECEIVE_ERROR`, `TYPE_SEND_ERROR`
- Helper methods in `NetworkException`: `isDnsError()`, `isConnectionError()`, `isSslError()`, `isReceiveError()`, `isSendError()`, `getErrorTypeDescription()`
- `isConnectionTimeout()` method in `TimeoutException` to distinguish between connection and request timeouts
- Enhanced exception context: URL, HTTP code, and cURL error code are now included in all exceptions
- Exception information in async results: `exception` and `exception_type` fields added to result arrays

### Improved
- Exception handling now distinguishes between network/timeout errors (exceptions) and HTTP error codes (valid responses)
- Network error detection with automatic classification by error type
- Code organization: reduced duplication through abstract base class
- Test coverage increased to 74.56% with comprehensive error handling tests
- Exception messages now include more context (URL, error type, timeout type)

### Changed
- All HTTP client classes now extend `AbstractHttpClient` instead of directly implementing `IHttpClient`
- Exception throwing is enabled by default in `HttpClient` (can be disabled with `throwExceptions(false)`)
- Error storage: exceptions are automatically stored in `$errors` array even when thrown

### Fixed
- HTTP error codes (4xx, 5xx) are now treated as valid responses rather than exceptions
- Improved error context in exception messages

## [1.0.0] - 2026-01-18

### Added
- Initial release of gemvc/http-client package
- `IHttpClient` interface for common HTTP client methods
- `HttpClient` - Synchronous HTTP client for Apache/Nginx
- `SwooleHttpClient` - Swoole-optimized synchronous HTTP client
- `AsyncHttpClient` - Asynchronous HTTP client for Apache/Nginx
- `SwooleAsyncHttpClient` - Swoole-optimized asynchronous HTTP client
- Exception classes: `HttpClientException`, `TimeoutException`, `NetworkException`
- Comprehensive unit and integration tests
- Full backward compatibility with GEMVC framework

### Features
- Support for GET, POST, PUT requests
- Form data, multipart, and raw body support
- SSL/TLS configuration
- Retry logic with configurable backoff
- Configurable timeouts
- Concurrent request execution (async)
- Fire-and-forget mode for non-blocking background tasks
- Environment-aware implementation selection
