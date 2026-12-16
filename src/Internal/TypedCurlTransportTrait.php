<?php

declare(strict_types=1);

namespace Gemvc\Http\Client\Internal;

use Gemvc\Http\Client\Exception\HttpClientException;
use Gemvc\Http\Client\Exception\NetworkException;
use Gemvc\Http\Client\Exception\TimeoutException;
use Gemvc\Http\Client\HttpRequest;
use Gemvc\Http\Client\HttpResponse;

/** @internal Common bounded request setup, completion and safe-method retry policy. */
trait TypedCurlTransportTrait
{
    /** @return array{handle: \CurlHandle, buffer: ResponseBuffer} */
    private function createTypedTransfer(HttpRequest $request): array
    {
        if (!extension_loaded('curl')) {
            throw new HttpClientException('The cURL extension is required for this transport.', 0, null, $request->url);
        }
        $ch = curl_init($request->url);
        if ($ch === false) {
            throw new HttpClientException('HTTP client initialization failed.', 0, null, $request->url);
        }
        $buffer = new ResponseBuffer($request);
        $this->applyCommonCurlOptions($ch);
        $options = [
            CURLOPT_CONNECTTIMEOUT => $this->connect_timeout > 0 ? $this->connect_timeout : 10,
            CURLOPT_TIMEOUT => $this->timeout > 0 ? $this->timeout : 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HEADERFUNCTION => [$buffer, 'receiveHeader'],
            CURLOPT_WRITEFUNCTION => [$buffer, 'receiveBody'],
        ];
        if ($request->method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        $headers = [];
        $hasContentType = false;
        foreach ($request->headers as $name => $value) {
            $headers[] = $value === '' ? $name . ';' : $name . ': ' . $value;
            if (strtolower($name) === 'content-type') {
                $hasContentType = true;
            }
        }
        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
            if (!$hasContentType) {
                $headers[] = 'Content-Type: application/octet-stream';
            }
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        if (!curl_setopt_array($ch, $options)) {
            throw new HttpClientException('Unable to configure HTTP request.', 0, null, $request->url);
        }
        return ['handle' => $ch, 'buffer' => $buffer];
    }

    /** @param array{handle: \CurlHandle, buffer: ResponseBuffer} $transfer */
    private function completeTypedTransfer(HttpRequest $request, array $transfer, int $errorCode): HttpResponse
    {
        $ch = $transfer['handle'];
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $transfer['buffer']->assertValid($status, $errorCode);
        if ($errorCode !== CURLE_OK || $status < 100 || $status > 599) {
            $error = curl_error($ch);
            if ($error === '' && $errorCode !== CURLE_OK) {
                $error = (string) curl_strerror($errorCode);
            }
            throw $this->createException($request->url, $error, $status, $errorCode);
        }
        return $transfer['buffer']->response($status);
    }

    private function shouldRetryTyped(HttpRequest $request, HttpResponse|HttpClientException $outcome): bool
    {
        if (!in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }
        if ($outcome instanceof HttpResponse) {
            return $this->shouldRetry('', $outcome->statusCode);
        }
        if ($outcome instanceof NetworkException || $outcome instanceof TimeoutException) {
            return $this->shouldRetry($outcome->getMessage(), $outcome->getHttpCode());
        }
        return false;
    }
}
