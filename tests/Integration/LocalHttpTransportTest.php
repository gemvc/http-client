<?php

declare(strict_types=1);

namespace Tests\Integration;

use Gemvc\Http\Client\AsyncHttpClient;
use Gemvc\Http\Client\Exception\ResponseLimitException;
use Gemvc\Http\Client\Exception\HttpClientException;
use Gemvc\Http\Client\HttpResponse;
use Gemvc\Http\Client\HttpClient;
use Gemvc\Http\Client\HttpRequest;
use PHPUnit\Framework\TestCase;

final class LocalHttpTransportTest extends TestCase
{
    /** @var resource|null */
    private static $process = null;
    private static string $baseUrl = '';
    private static string $counterFile = '';
    private static string $logFile = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new \RuntimeException('Failed to reserve test port: ' . $errstr);
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if ($address === false) {
            throw new \RuntimeException('Failed to discover test address.');
        }

        $counter = tempnam(sys_get_temp_dir(), 'gemvc-http-count-');
        $log = tempnam(sys_get_temp_dir(), 'gemvc-http-log-');
        if ($counter === false || $log === false) {
            throw new \RuntimeException('Failed to prepare test process files.');
        }
        self::$counterFile = $counter;
        self::$logFile = $log;
        file_put_contents($counter, '{}');
        self::$baseUrl = 'http://' . $address;
        $env = getenv();
        $env['GEMVC_HTTP_TEST_COUNTER'] = $counter;

        self::$process = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/../Fixtures/http-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            $env
        );
        if (!is_resource(self::$process)) {
            throw new \RuntimeException('Failed to launch test server.');
        }
        fclose($pipes[0]);
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                return;
            }
            usleep(20000);
        }
        self::tearDownAfterClass();
        throw new \RuntimeException('Local HTTP fixture failed to start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }
        foreach ([self::$counterFile, self::$logFile] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private static function countRequests(string $key): int
    {
        $counts = json_decode(file_get_contents(self::$counterFile), true, 512, JSON_THROW_ON_ERROR);
        return (int) ($counts[$key] ?? 0);
    }

    public function testSyncRawBytesMethodsAndHeadersWithIsolatedState(): void
    {
        $client = new HttpClient();
        // These mutable legacy values must not leak into the new request.
        $client->authorizationHeader = 'Bearer legacy';
        $client->header = ['X-Legacy' => 'old'];
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $raw = "\x00\xffbody";
            $response = $client->send(new HttpRequest(
                $method,
                self::$baseUrl . '/echo?key=' . $method . '&page=1',
                ['Authorization' => 'Bearer fixture', 'Content-Type' => 'application/octet-stream'],
                $raw
            ));
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($method, $data['method']);
            self::assertSame(base64_encode($raw), $data['body']);
            self::assertSame('Bearer fixture', $data['authorization']);
            self::assertSame('application/octet-stream', $data['contentType']);
            self::assertSame('1', $data['query']['page']);
            self::assertSame(200, $response->statusCode);
            self::assertSame('application/json; charset=utf-8', $response->header('content-type'));
            self::assertSame(['first', 'second'], $response->headerValues('X-Fixture'));
        }

        $next = $client->send(new HttpRequest('GET', self::$baseUrl . '/echo?key=anonymous'));
        $data = json_decode($next->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($data['authorization']);
        self::assertSame('Bearer legacy', $client->authorizationHeader);
        self::assertSame(['X-Legacy' => 'old'], $client->header);
    }

    public function testHttpErrorEmptyAndRedirectRemainResponses(): void
    {
        $client = new HttpClient();
        $response = $client->send(new HttpRequest('GET', self::$baseUrl . '/error'));
        self::assertSame(422, $response->statusCode);
        self::assertFalse($response->isSuccessful());
        self::assertNotSame('', $response->body);

        $response = $client->send(new HttpRequest('GET', self::$baseUrl . '/empty'));
        self::assertSame(204, $response->statusCode);
        self::assertSame('', $response->body);

        $response = $client->send(new HttpRequest('HEAD', self::$baseUrl . '/echo?key=head'));
        self::assertSame(200, $response->statusCode);
        self::assertSame('', $response->body);

        $response = $client->send(new HttpRequest('GET', self::$baseUrl . '/redirect'));
        self::assertSame(302, $response->statusCode);
        self::assertSame('/echo?key=redirect-target', $response->header('Location'));
        self::assertSame(0, self::countRequests('redirect-target'));
    }

    public function testBodyLimitAbortsTransferWithoutRetry(): void
    {
        $client = (new HttpClient())->setRetries(2, 0);
        try {
            $client->send(new HttpRequest('GET', self::$baseUrl . '/large?key=body-limit', maxResponseBytes: 1024));
            self::fail('Expected response limit failure.');
        } catch (ResponseLimitException $e) {
            self::assertSame('body', $e->section);
            self::assertSame(1024, $e->limitBytes);
        }
        self::assertSame(1, self::countRequests('body-limit'));
    }

    public function testHeaderLimitAbortsTransferWithoutRetry(): void
    {
        $client = (new HttpClient())->setRetries(2, 0);
        try {
            $client->send(new HttpRequest('GET', self::$baseUrl . '/header-large?key=header-limit', maxHeaderBytes: 1024));
            self::fail('Expected header limit failure.');
        } catch (ResponseLimitException $e) {
            self::assertSame('headers', $e->section);
        }
        self::assertSame(1, self::countRequests('header-limit'));
    }

    public function testConfiguredStatusRetryOnlyForSafeMethod(): void
    {
        $client = (new HttpClient())->setRetries(2, 0, [503]);
        $result = $client->send(new HttpRequest('GET', self::$baseUrl . '/retry?key=retry-get'));
        self::assertSame(200, $result->statusCode);
        self::assertSame(2, self::countRequests('retry-get'));

        $result = $client->send(HttpRequest::json('POST', self::$baseUrl . '/retry?key=retry-post', ['x' => 1]));
        self::assertSame(503, $result->statusCode);
        self::assertSame(1, self::countRequests('retry-post'));
    }

    public function testAsyncReadsCompletedTransferExactlyOncePerRequest(): void
    {
        $client = (new AsyncHttpClient())->setTimeouts(3, 5)->setMaxConcurrency(3);
        $client->addPost('first', self::$baseUrl . '/echo?key=async-first', ['value' => 1]);
        $client->addPost('second', self::$baseUrl . '/echo?key=async-second', ['value' => 2]);
        $client->addGet('third', self::$baseUrl . '/echo?key=async-third');
        $results = $client->executeAll();

        foreach (['first', 'second', 'third'] as $id) {
            self::assertTrue($results[$id]['success']);
            self::assertSame(200, $results[$id]['http_code']);
            $body = json_decode($results[$id]['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('async-' . $id, $body['query']['key']);
            self::assertSame(1, $body['count']);
            self::assertSame(1, self::countRequests('async-' . $id));
        }
    }

    public function testTypedBatchPreservesKeysAndIsolatesFailuresAndLegacyState(): void
    {
        $client = (new AsyncHttpClient())->setMaxConcurrency(2)->setTimeouts(3, 5)->setRetries(1, 0, [503]);
        $client->addGet('legacy', self::$baseUrl . '/echo?key=legacy-untouched');
        $results = $client->sendAll([
            'raw' => new HttpRequest('PATCH', self::$baseUrl . '/echo?key=batch-raw', ['Authorization' => 'Bearer one'], "\x00\xffbody"),
            'limit' => new HttpRequest('GET', self::$baseUrl . '/large?key=batch-limit', maxResponseBytes: 1024),
            'retry' => new HttpRequest('GET', self::$baseUrl . '/retry?key=batch-retry'),
            'post' => HttpRequest::json('POST', self::$baseUrl . '/retry?key=batch-post', ['x' => 1]),
            'headers' => new HttpRequest('GET', self::$baseUrl . '/header-large?key=batch-header-limit', maxHeaderBytes: 1024),
            42 => new HttpRequest('GET', self::$baseUrl . '/redirect?key=batch-redirect'),
            'http' => new HttpRequest('GET', self::$baseUrl . '/error?key=batch-error'),
        ]);
        self::assertSame(['raw', 'limit', 'retry', 'post', 'headers', 42, 'http'], array_keys($results));
        self::assertInstanceOf(HttpResponse::class, $results['raw']);
        $data = json_decode($results['raw']->body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('PATCH', $data['method']);
        self::assertSame('Bearer one', $data['authorization']);
        self::assertSame(base64_encode("\x00\xffbody"), $data['body']);
        self::assertSame(['first', 'second'], $results['raw']->headerValues('X-Fixture'));
        self::assertInstanceOf(ResponseLimitException::class, $results['limit']);
        self::assertSame('body', $results['limit']->section);
        self::assertInstanceOf(ResponseLimitException::class, $results['headers']);
        self::assertSame('headers', $results['headers']->section);
        self::assertInstanceOf(HttpResponse::class, $results['retry']);
        self::assertSame(200, $results['retry']->statusCode);
        self::assertInstanceOf(HttpResponse::class, $results['post']);
        self::assertSame(503, $results['post']->statusCode);
        self::assertSame(302, $results[42]->statusCode);
        self::assertSame(422, $results['http']->statusCode);
        self::assertSame(1, self::countRequests('batch-raw'));
        self::assertSame(1, self::countRequests('batch-limit'));
        self::assertSame(1, self::countRequests('batch-header-limit'));
        self::assertSame(2, self::countRequests('batch-retry'));
        self::assertSame(1, self::countRequests('batch-post'));
        self::assertSame(0, self::countRequests('redirect-target'));
        self::assertSame(0, self::countRequests('legacy-untouched'));
        self::assertSame(1, $client->getQueueSize());
        self::assertFalse($client->hasErrors());
        self::assertSame([], $client->sendAll([]));
    }

    public function testTypedBatchReportsConnectionFailureWithoutLosingOtherResponses(): void
    {
        // Local address without an HTTP listener.
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $client = (new AsyncHttpClient())->setTimeouts(1, 2);
        $results = $client->sendAll([
            'failed' => new HttpRequest('GET', 'http://' . $address),
            'ok' => new HttpRequest('GET', self::$baseUrl . '/echo?key=batch-after-failure'),
        ]);
        self::assertInstanceOf(HttpClientException::class, $results['failed']);
        self::assertInstanceOf(HttpResponse::class, $results['ok']);
        self::assertSame(200, $results['ok']->statusCode);
    }

    public function testTypedBatchReallyRunsConcurrentlyAndDoesNotPromoteTrailers(): void
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/concurrency-server.php'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            stream_set_timeout($pipes[1], 5);
            $address = trim((string) fgets($pipes[1]));
            self::assertNotSame('', $address);
            $url = 'http://' . $address;
            $client = (new AsyncHttpClient())->setMaxConcurrency(2)->setTimeouts(2, 5);
            $results = $client->sendAll([
                'first' => new HttpRequest('GET', $url . '/first'),
                'second' => new HttpRequest('GET', $url . '/second'),
            ]);
            foreach ($results as $result) {
                self::assertInstanceOf(HttpResponse::class, $result);
                self::assertSame('ok', $result->body);
                self::assertSame(['trusted'], $result->headerValues('X-Signature'));
                self::assertNull($result->header('X-Trailer'));
            }
            fclose($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ([1, 2] as $i) {
                    if (is_resource($pipes[$i])) {
                        fclose($pipes[$i]);
                    }
                }
                proc_close($process);
            }
        }
    }
}
