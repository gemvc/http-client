<?php

declare(strict_types=1);

namespace Gemvc\Http\Client;

interface HttpClientInterface
{
    /** @throws Exception\HttpClientException for transport or response-limit failure. */
    public function send(HttpRequest $request): HttpResponse;
}
