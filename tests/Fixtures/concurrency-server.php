<?php
declare(strict_types=1);

// Do not send either response until both independent requests arrive.
// A sequential implementation cannot pass this fixture.
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    throw new RuntimeException($errstr);
}
echo stream_socket_get_name($server, false) . PHP_EOL;
fflush(STDOUT);
$connections = [];
try {
    for ($i = 0; $i < 2; $i++) {
        $connection = stream_socket_accept($server, 4);
        if ($connection === false) {
            throw new RuntimeException('Expected two concurrent requests.');
        }
        stream_set_timeout($connection, 4);
        do {
            $line = fgets($connection);
            if ($line === false) {
                throw new RuntimeException('Incomplete request.');
            }
        } while ($line !== "\r\n");
        $connections[] = $connection;
    }
    foreach ($connections as $connection) {
        fwrite($connection, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nTrailer: X-Signature, X-Trailer\r\nX-Signature: trusted\r\nConnection: close\r\n\r\n2\r\nok\r\n0\r\nX-Signature: untrusted\r\nX-Trailer: injected\r\n\r\n");
    }
} finally {
    foreach ($connections as $connection) {
        fclose($connection);
    }
    fclose($server);
}
