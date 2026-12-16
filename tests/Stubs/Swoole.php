<?php

namespace Swoole;

class Coroutine
{
    public static function create(callable $callback): int|false
    {
        return 1;
    }
    public static function getCid(): int
    {
        return -1;
    }
    public static function sleep(float $seconds): void
    {
    }
}

namespace Swoole\Coroutine;

class Scheduler
{
    public function add(callable $callback): void {}
    public function start(): bool { return true; }
}
class System
{
    public static function sleep(float $seconds): bool { return true; }
}

class Barrier
{
    public static function make(): self
    {
        return new self();
    }
    public static function wait(self $barrier): void
    {
    }
}

class Channel
{
    public function __construct(int $capacity = 1)
    {
    }
    public function push(mixed $data, float $timeout = -1): bool
    {
        return true;
    }
    public function pop(float $timeout = -1): mixed
    {
        return true;
    }
}

namespace Swoole\Coroutine\Http;

class Client
{
    public int $errCode = 0;
    public string $errMsg = '';
    public array $headers = [];

    public function __construct(string $host, int $port = 80, bool $ssl = false)
    {
    }
    public function set(array $settings): bool
    {
        return true;
    }
    public function setHeaders(array $headers): bool
    {
        return true;
    }
    public function setMethod(string $method): bool
    {
        return true;
    }
    public function setData(mixed $data): bool
    {
        return true;
    }
    public function execute(string $path): bool
    {
        return true;
    }
    public function getBody(): string|false
    {
        return '';
    }
    public function getStatusCode(): int|false
    {
        return 200;
    }
    public function close(): bool
    {
        return true;
    }
}

namespace OpenSwoole;
class Coroutine extends \Swoole\Coroutine {}
namespace OpenSwoole\Coroutine;
class Scheduler extends \Swoole\Coroutine\Scheduler {}
class System extends \Swoole\Coroutine\System {}
class Channel extends \Swoole\Coroutine\Channel {}
namespace OpenSwoole\Coroutine\Http;
class Client extends \Swoole\Coroutine\Http\Client {}
