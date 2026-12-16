<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Gemvc\Http\Client\SwooleHttpClient;

$base = $argv[1] ?? throw new RuntimeException('Fixture URL required.');
if (!extension_loaded('swoole') && !extension_loaded('openswoole')) {
    throw new RuntimeException('Native extension required; stubs are not permitted.');
}
function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$client = (new SwooleHttpClient())->setMaxConcurrency(2)->setTimeouts(2, 5)->setRetries(1, 10);
$callbacks = [];
$client->addGet('get', $base . '/echo?key=native-get', ['extra' => 'yes'])
    ->addPost('post', $base . '/echo?key=native-post', ['hello' => 'world'], ['content-type' => 'application/json'])
    ->addGet('retry', $base . '/retry?key=native-get-retry')
    ->addPost('post-error', $base . '/retry?key=native-post-retry', ['x' => 1])
    ->addGet('bad', 'not-an-http-url')
    ->addGet('http-error', $base . '/error?key=native-error');
foreach (['get', 'post', 'retry', 'post-error', 'bad', 'http-error'] as $id) {
    $client->onResponse($id, function (array $result, string $id) use (&$callbacks): void {
        $callbacks[$id] = ($callbacks[$id] ?? 0) + 1;
        if ($id === 'bad') {
            throw new RuntimeException('Intentional callback failure.');
        }
    });
}
$results = $client->executeAll();
check(count($results) === 6 && count($callbacks) === 6 && array_sum($callbacks) === 6, 'Incomplete results or duplicate callbacks');
check($client->getQueueSize() === 0, 'Queue was not emptied');
check($results['get']['success'] && $results['get']['http_code'] === 200, 'GET failed');
$get = json_decode($results['get']['body'], true, flags: JSON_THROW_ON_ERROR);
check($get['query']['extra'] === 'yes' && $get['count'] === 1, 'GET query or count mismatch');
$post = json_decode($results['post']['body'], true, flags: JSON_THROW_ON_ERROR);
check($results['post']['success'] && $post['count'] === 1 && base64_decode($post['body']) === '{"hello":"world"}', 'POST payload or count mismatch');
$retry = json_decode($results['retry']['body'], true, flags: JSON_THROW_ON_ERROR);
check($results['retry']['http_code'] === 200 && $retry['count'] === 2, 'Safe retry failed');
$postError = json_decode($results['post-error']['body'], true, flags: JSON_THROW_ON_ERROR);
check($results['post-error']['http_code'] === 503 && $postError['count'] === 1, 'POST was retried');
check(!$results['bad']['success'] && $results['bad']['error'] !== '', 'Invalid URL not reported');
check(!$results['http-error']['success'] && $results['http-error']['http_code'] === 422, 'HTTP error lost');
check($client->executeAll() === [], 'Empty executeAll failed');

$scheduler = extension_loaded('openswoole') ? new \OpenSwoole\Coroutine\Scheduler() : new \Swoole\Coroutine\Scheduler();
$scheduler->add(function () use ($base): void {
    $channel = extension_loaded('openswoole') ? new \OpenSwoole\Coroutine\Channel(1) : new \Swoole\Coroutine\Channel(1);
    $client = new SwooleHttpClient();
    $client->addGet('background', $base . '/echo?key=native-background')
        ->onResponse('background', static function (array $result) use ($channel): void {
            $channel->push($result);
        });
    check($client->fireAndForget(), 'Background scheduling failed');
    check($client->getQueueSize() === 0, 'Background queue not cleared');
    $result = $channel->pop(10);
    check(is_array($result) && $result['success'], 'Background callback failed');
    $body = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
    check($body['count'] === 1, 'Background request executed more than once');
    $client->addGet('inner', $base . '/echo?key=native-inner');
    check($client->executeAll()['inner']['success'], 'Nested executeAll failed');
});
check($scheduler->start(), 'Scheduler failed');
echo "Native HTTP runtime checks passed\n";
