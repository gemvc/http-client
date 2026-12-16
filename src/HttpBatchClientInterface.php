<?php

declare(strict_types=1);

namespace Gemvc\Http\Client;

use Gemvc\Http\Client\Exception\HttpClientException;

interface HttpBatchClientInterface
{
    /**
     * Execute independent requests and preserve their keys and input order.
     * Each response or transport failure is returned independently.
     *
     * @param array<array-key, HttpRequest> $requests
     * @return array<array-key, HttpResponse|HttpClientException>
     */
    public function sendAll(array $requests): array;
}
