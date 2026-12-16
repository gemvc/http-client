<?php

namespace Gemvc\Http\Client;

// Support both Swoole and OpenSwoole - use fully qualified names at runtime

/**
 * Swoole-native Asynchronous HTTP Client
 * 
 * Uses Swoole Coroutines for high-performance non-blocking HTTP requests.
 * optimized for "fire and forget" and concurrent execution.
 */
class SwooleHttpClient extends AbstractHttpClient implements IHttpClient
{
    /**
     * Pending requests queue
     * 
     * @var array<int, array{id: string, url: string, method: string, data: mixed, headers: array<string, string>, options: array<string, mixed>}>
     */
    private array $requestQueue = [];

    /**
     * Response callbacks: ['requestId' => callable]
     * 
     * @var array<string, callable>
     */
    private array $responseCallbacks = [];

    /**
     * Maximum concurrent requests
     */
    /** @var positive-int */
    private int $maxConcurrency = 20;
    
    /**
     * Cached class names for Swoole/OpenSwoole compatibility
     */
    /** @var class-string<\Swoole\Coroutine|\OpenSwoole\Coroutine> */
    private string $coroutineClass;
    /** @var class-string<\Swoole\Coroutine\Http\Client|\OpenSwoole\Coroutine\Http\Client> */
    private string $clientClass;
    private bool $isOpenSwoole;

    public function __construct()
    {
        $this->userAgent = 'gemvc-swoole-client';
        
        // Support both Swoole and OpenSwoole
        $isOpenSwoole = $this->isOpenSwoole = extension_loaded('openswoole');
        $this->coroutineClass = $isOpenSwoole ? 'OpenSwoole\Coroutine' : 'Swoole\Coroutine';
        $this->clientClass = $isOpenSwoole ? 'OpenSwoole\Coroutine\Http\Client' : 'Swoole\Coroutine\Http\Client';
    }

    /**
     * Set maximum concurrent requests
     * 
     * @param int $maxConcurrency
     * @return static
     */
    public function setMaxConcurrency(int $maxConcurrency): static
    {
        $this->maxConcurrency = max(1, $maxConcurrency);
        return $this;
    }

    /**
     * Add a GET request to the queue
     * 
     * @param string $requestId
     * @param string $url
     * @param array<string, mixed> $queryParams
     * @param array<string, string> $headers
     * @return static
     */
    public function addGet(string $requestId, string $url, array $queryParams = [], array $headers = []): static
    {
        if (!empty($queryParams)) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($queryParams);
        }
        return $this->addRequest($requestId, $url, 'GET', [], $headers);
    }

    /**
     * Add a POST request to the queue
     * 
     * @param string $requestId
     * @param string $url
     * @param array<mixed> $postData
     * @param array<string, string> $headers
     * @return static
     */
    public function addPost(string $requestId, string $url, array $postData = [], array $headers = []): static
    {
        return $this->addRequest($requestId, $url, 'POST', $postData, $headers);
    }

    /**
     * Add a PUT request to the queue
     * 
     * @param string $requestId
     * @param string $url
     * @param array<mixed> $putData
     * @param array<string, string> $headers
     * @return static
     */
    public function addPut(string $requestId, string $url, array $putData = [], array $headers = []): static
    {
        return $this->addRequest($requestId, $url, 'PUT', $putData, $headers);
    }

    /**
     * Add a generic request
     * 
     * @param string $requestId
     * @param string $url
     * @param string $method
     * @param mixed $data
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @return static
     */
    public function addRequest(string $requestId, string $url, string $method = 'GET', mixed $data = [], array $headers = [], array $options = []): static
    {
        $this->requestQueue[] = [
            'id' => $requestId,
            'url' => $url,
            'method' => strtoupper($method),
            'data' => $data,
            'headers' => $headers,
            'options' => $options
        ];
        return $this;
    }

    /**
     * Set response callback for a specific request
     * 
     * @param string $requestId
     * @param callable $callback
     * @return static
     */
    public function onResponse(string $requestId, callable $callback): static
    {
        $this->responseCallbacks[$requestId] = $callback;
        return $this;
    }

    /** Schedule the queue without waiting. False means it was not accepted. */
    public function fireAndForget(): bool
    {
        if (empty($this->requestQueue) || !$this->hasNativeRuntime()) {
            return false;
        }
        $queue = $this->requestQueue;
        $callbacks = $this->responseCallbacks;
        $this->clearQueue();
        $coroutine = $this->coroutineClass;
        $id = $coroutine::create(function () use ($queue, $callbacks): void {
            $this->processQueue($queue, $callbacks);
        });
        if ($id === false) {
            $this->requestQueue = $queue;
            $this->responseCallbacks = $callbacks;
            return false;
        }
        return true;
    }

    /**
     * Execute every queued request and wait for every result.
     * @return array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float}>
     */
    public function executeAll(): array
    {
        if (empty($this->requestQueue)) {
            return [];
        }
        if (!$this->hasNativeRuntime()) {
            throw new \RuntimeException('Swoole or OpenSwoole extension is required.');
        }

        $queue = $this->requestQueue;
        $callbacks = $this->responseCallbacks;
        $this->clearQueue();
        $coroutine = $this->coroutineClass;
        if ($coroutine::getCid() >= 0) {
            return $this->processQueue($queue, $callbacks);
        }

        $results = [];
        $scheduler = $this->isOpenSwoole
            ? new \OpenSwoole\Coroutine\Scheduler()
            : new \Swoole\Coroutine\Scheduler();
        $scheduler->add(function () use ($queue, $callbacks, &$results): void {
            $results = $this->processQueue($queue, $callbacks);
        });
        if (!$scheduler->start()) {
            throw new \RuntimeException('Unable to start coroutine scheduler.');
        }
        return $results;
    }

    public function clearQueue(): static
    {
        $this->requestQueue = [];
        $this->responseCallbacks = [];
        return $this;
    }

    public function getQueueSize(): int
    {
        return count($this->requestQueue);
    }

    private function hasNativeRuntime(): bool
    {
        return extension_loaded('swoole') || extension_loaded('openswoole');
    }

    /**
     * Bounded batches use a completion channel rather than an optional barrier.
     * @param array<int, array{id: string, url: string, method: string, data: mixed, headers: array<string, string>, options: array<string, mixed>}> $queue
     * @param array<string, callable> $callbacks
     * @return array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float}>
     */
    private function processQueue(array $queue, array $callbacks): array
    {
        $results = [];
        $coroutine = $this->coroutineClass;
        foreach (array_chunk($queue, $this->maxConcurrency) as $batch) {
            $done = $this->isOpenSwoole
                ? new \OpenSwoole\Coroutine\Channel(count($batch))
                : new \Swoole\Coroutine\Channel(count($batch));
            foreach ($batch as $request) {
                $id = $coroutine::create(function () use ($request, $callbacks, $done, &$results): void {
                    try {
                        $result = $this->executeSingleRequest($request);
                    } catch (\Throwable $e) {
                        $result = $this->createErrorResult('Native HTTP request failed: ' . $e->getMessage());
                    }
                    $results[$request['id']] = $result;
                    try {
                        if (isset($callbacks[$request['id']])) {
                            ($callbacks[$request['id']])($result, $request['id']);
                        }
                    } catch (\Throwable) {
                        // A callback must not prevent completion of other requests.
                    } finally {
                        $done->push(true);
                    }
                });
                if ($id === false) {
                    $result = $this->createErrorResult('Unable to create request coroutine.');
                    $results[$request['id']] = $result;
                    try {
                        if (isset($callbacks[$request['id']])) {
                            ($callbacks[$request['id']])($result, $request['id']);
                        }
                    } catch (\Throwable) {
                    } finally {
                        $done->push(true);
                    }
                }
            }
            foreach ($batch as $_) {
                if ($done->pop() !== true) {
                    throw new \RuntimeException('Coroutine completion channel failed.');
                }
            }
        }
        return $results;
    }

    /**
     * @param array{id: string, url: string, method: string, data: mixed, headers: array<string, string>, options: array<string, mixed>} $request
     * @return array{success: bool, body: string, http_code: int, error: string, duration: float}
     */
    private function executeSingleRequest(array $request): array
    {
        $parts = parse_url($request['url']);
        if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) {
            return $this->createErrorResult('Invalid HTTP(S) URL.');
        }
        $host = $parts['host'];
        $ssl = $parts['scheme'] === 'https';
        $port = $parts['port'] ?? ($ssl ? 443 : 80);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $headers = $request['headers'];
        $lower = array_change_key_case($headers, CASE_LOWER);
        if (!isset($lower['user-agent'])) {
            $headers['User-Agent'] = $this->userAgent;
        }

        $data = $request['data'];
        $hasData = $data !== null && $data !== [];
        if ($hasData && str_contains(strtolower($lower['content-type'] ?? ''), 'application/json')) {
            try {
                $data = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return $this->createErrorResult('JSON encoding failed: ' . $e->getMessage());
            }
        }
        if ($hasData && !is_array($data) && !is_string($data)) {
            return $this->createErrorResult('Native request body must be an array or string.');
        }

        $attempts = in_array($request['method'], ['GET', 'HEAD', 'OPTIONS'], true) ? $this->max_retries + 1 : 1;
        $clientClass = $this->clientClass;
        for ($attempt = 1; ; $attempt++) {
            $client = new $clientClass($host, $port, $ssl);
            $start = hrtime(true);
            try {
                $settings = [
                    'timeout' => $this->timeout > 0 ? $this->timeout : 30,
                    'connect_timeout' => $this->connect_timeout > 0 ? $this->connect_timeout : 10,
                    'keep_alive' => false,
                ];
                if ($ssl) {
                    $settings['ssl_verify_peer'] = $this->ssl_verify_peer;
                    $settings['ssl_host_name'] = $host;
                    foreach (['ssl_cert_file' => $this->ssl_cert, 'ssl_key_file' => $this->ssl_key, 'ssl_cafile' => $this->ssl_ca] as $key => $value) {
                        if ($value !== null) {
                            $settings[$key] = $value;
                        }
                    }
                }
                if ($client->set($settings) === false || $client->setHeaders($headers) === false || $client->setMethod($request['method']) === false) {
                    return $this->createErrorResult('Unable to configure native HTTP client.');
                }
                if ($hasData && $client->setData($data) === false) {
                    return $this->createErrorResult('Unable to set native HTTP request body.');
                }
                $success = $client->execute($path);
                $status = (int) $client->getStatusCode();
                $body = (string) $client->getBody();
                $error = $client->errMsg;
                $errorCode = $client->errCode;
            } finally {
                $client->close();
            }
            $duration = (hrtime(true) - $start) / 1e9;
            if ($attempt < $attempts && $this->shouldRetry($success ? '' : $error, $status)) {
                $this->waitForRetry();
                continue;
            }
            if ($success && $status > 0) {
                return [
                    'success' => $status >= 200 && $status < 400,
                    'body' => $body,
                    'http_code' => $status,
                    'error' => '',
                    'duration' => $duration,
                ];
            }
            return $this->createErrorResult("Swoole Client Error ($errorCode): $error. HTTP: $status", $duration);
        }
    }

    /** @return array{success: bool, body: string, http_code: int, error: string, duration: float} */
    private function createErrorResult(string $message, float $duration = 0.0): array
    {
        return [
            'success' => false,
            'body' => '',
            'http_code' => 0,
            'error' => $message,
            'duration' => $duration,
        ];
    }

    protected function waitForRetry(): void
    {
        if ($this->retry_delay_ms > 0) {
            if ($this->isOpenSwoole) {
                \OpenSwoole\Coroutine\System::sleep($this->retry_delay_ms / 1000);
            } else {
                \Swoole\Coroutine\System::sleep($this->retry_delay_ms / 1000);
            }
        }
    }
}
