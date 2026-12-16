<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$key = (string) ($_GET['key'] ?? $path);
$counterFile = getenv('GEMVC_HTTP_TEST_COUNTER');
$counts = file_exists($counterFile) ? json_decode(file_get_contents($counterFile), true) : [];
$counts[$key] = ($counts[$key] ?? 0) + 1;
file_put_contents($counterFile, json_encode($counts), LOCK_EX);

if ($path === '/large') {
    header('Content-Type: application/octet-stream');
    echo str_repeat('x', 8192);
    return;
}

if ($path === '/header-large') {
    for ($i = 0; $i < 20; $i++) {
        header('X-Padding-' . $i . ': ' . str_repeat('a', 256));
    }
    echo 'ok';
    return;
}

if ($path === '/empty') {
    http_response_code(204);
    return;
}

if ($path === '/redirect') {
    header('Location: /echo?key=redirect-target', true, 302);
    return;
}

if ($path === '/retry' && $counts[$key] === 1) {
    http_response_code(503);
}

if ($path === '/error') {
    http_response_code(422);
}

header('Content-Type: application/json; charset=utf-8');
header('X-Fixture: first');
header('X-Fixture: second', false);
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'body' => base64_encode(file_get_contents('php://input')),
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'contentType' => $_SERVER['CONTENT_TYPE'] ?? null,
    'query' => $_GET,
    'count' => $counts[$key],
], JSON_THROW_ON_ERROR);
