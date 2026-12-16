<?php

declare(strict_types=1);

namespace Tests\Unit;

use Gemvc\Http\Client\HttpRequest;
use Gemvc\Http\Client\HttpResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class HttpMessageTest extends TestCase
{
    public function testJsonRequestPreservesQueryAndEncodesExactlyOnce(): void
    {
        $request = HttpRequest::json('PATCH', 'https://example.test/items?x=1', ['name' => 'demo']);
        self::assertSame('PATCH', $request->method);
        self::assertSame('https://example.test/items?x=1', $request->url);
        self::assertSame('application/json', $request->headers['Content-Type']);
        self::assertSame('{"name":"demo"}', $request->body);
    }

    /** @dataProvider invalidRequestProvider */
    public function testRejectsInvalidRequest(string $method, string $url, array $headers, ?string $body, int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpRequest($method, $url, $headers, $body, $limit);
    }

    public static function invalidRequestProvider(): array
    {
        return [
            ['GET', 'file:///etc/hosts', [], null, 1024],
            ['GET', '/relative', [], null, 1024],
            ['GET', 'https://name:password@example.test', [], null, 1024],
            ['GET', 'https://example.test/#fragment', [], null, 1024],
            ['GET', 'https://example.test', ['X-Test' => "bad\r\nInjected: true"], null, 1024],
            ['GET', 'https://example.test', ['Authorization' => 'a', 'authorization' => 'b'], null, 1024],
            ['GET', 'https://example.test', ['Host' => 'other.test'], null, 1024],
            ['GET', 'https://example.test', ['Content-Length' => '99'], null, 1024],
            ['POST', 'https://example.test', ['Transfer-Encoding' => 'chunked'], 'x', 1024],
            ['GET', 'https://example.test', [], 'not supported', 1024],
            ['GET', 'https://example.test', [], null, 0],
            ['CONNECT', 'https://example.test', [], null, 1024],
        ];
    }

    public function testJsonFactoryRejectsNonStringHeaderNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HttpRequest::json('POST', 'https://example.test', [], [123 => 'invalid']);
    }

    public function testResponsePreservesRepeatedHeaderValuesAndRejectsAmbiguousSingleHeader(): void
    {
        $response = new HttpResponse(200, ['x-test' => ['a', 'b'], 'content-type' => ['application/json']], '{}', 0.1);
        self::assertSame(['a', 'b'], $response->headerValues('X-Test'));
        self::assertSame('application/json', $response->header('Content-Type'));
        self::assertNull($response->header('missing'));
        self::assertTrue($response->isSuccessful());
        $this->expectException(\UnexpectedValueException::class);
        $response->header('X-Test');
    }
}
