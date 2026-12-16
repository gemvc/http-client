<?php

declare(strict_types=1);

namespace Gemvc\Http\Client\Exception;

final class ResponseLimitException extends HttpClientException
{
    public function __construct(
        public readonly string $section,
        public readonly int $limitBytes,
        string $url,
        int $httpCode,
        int $curlErrorCode,
    ) {
        parent::__construct(
            "HTTP response {$section} exceeded {$limitBytes} bytes.",
            0,
            null,
            $url,
            $httpCode,
            $curlErrorCode,
        );
    }
}
