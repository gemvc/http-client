<?php

declare(strict_types=1);

namespace Tests\Unit;

use ErrorException;
use Gemvc\Http\Client\HttpClient;
use PHPUnit\Framework\TestCase;

class HttpClientCurlCleanupTest extends TestCase
{
    public function testCompletedAndFailedTransfersDoNotEmitDeprecations(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gemvc-curl-');
        $this->assertNotFalse($path);
        file_put_contents($path, 'response body');
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ($severity === E_DEPRECATED) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return false;
        });
        try {
            $client = new HttpClient();
            $this->assertSame('response body', $client->get('file://' . $path));
            $this->assertFalse($client->hasErrors());

            $client->throwExceptions(false);
            $this->assertFalse($client->get('file://' . $path . '.missing'));
            $this->assertTrue($client->hasErrors());
            $this->assertNotNull($client->getLastError());
        } finally {
            restore_error_handler();
            unlink($path);
        }
    }
}
