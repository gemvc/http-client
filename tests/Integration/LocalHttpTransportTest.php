<?php

declare(strict_types=1);

namespace Tests\Integration;

use Gemvc\Http\Client\AsyncHttpClient;
use Gemvc\Http\Client\Exception\ResponseLimitException;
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
}
