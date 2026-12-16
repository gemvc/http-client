<?php
declare(strict_types=1);

require $argv[1] ?? throw new RuntimeException('Autoload path required.');
use Gemvc\Http\Client\AsyncHttpClient;
use Gemvc\Http\Client\HttpClient;
use Gemvc\Http\Client\HttpRequest;
use Gemvc\Http\Client\HttpResponse;
use Gemvc\Http\Client\Exception\HttpClientException;

$port = $argv[2] ?? throw new RuntimeException('Port required.');
$ca = $argv[3] ?? throw new RuntimeException('CA path required.');
function requireResult(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$trustedUrl = 'https://localhost:' . $port . '/';
$mismatchUrl = 'https://127.0.0.1:' . $port . '/';
try {
    (new HttpClient())->setTimeouts(3, 5)->send(new HttpRequest('GET', $trustedUrl));
    throw new RuntimeException('Default client accepted an untrusted certificate.');
} catch (HttpClientException) {
    // Expected: the fixture CA is not in the host trust store.
}
$sync = (new HttpClient())->setTimeouts(3, 5)->setSsl(null, null, $ca);
requireResult($sync->send(new HttpRequest('GET', $trustedUrl))->statusCode === 200, 'Trusted sync TLS failed.');
try {
    $sync->send(new HttpRequest('GET', $mismatchUrl));
    throw new RuntimeException('Sync client accepted a mismatched hostname.');
} catch (HttpClientException) {
    // Expected.
}
$async = (new AsyncHttpClient())->setTimeouts(3, 5);
$result = $async->sendAll(['untrusted' => new HttpRequest('GET', $trustedUrl)]);
requireResult($result['untrusted'] instanceof HttpClientException, 'Batch accepted an untrusted certificate.');
$async->setSsl(null, null, $ca);
$result = $async->sendAll([
    'trusted' => new HttpRequest('GET', $trustedUrl),
    'mismatch' => new HttpRequest('GET', $mismatchUrl),
]);
requireResult($result['trusted'] instanceof HttpResponse && $result['trusted']->statusCode === 200, 'Trusted batch TLS failed.');
requireResult($result['mismatch'] instanceof HttpClientException, 'Batch accepted a mismatched hostname.');
echo "Release artifact and TLS verification passed\n";
