<?php

// php raw-server.php <log file> <port file>: an HTTP/1.1 server on a free 127.0.0.1 port, which it
// writes to the port file. Unlike php -S, which folds repeated request headers into one value, it
// logs each request's head as received: one JSON line per request, with the request line and
// every header line in order. Each request gets 200 and Connection: close; /set-cookie also sets
// the cookie jar=from-response. ?session=<value> sets the cookie sid=<value>, and ?echo=<value>
// returns the value as "echo"; a value is a to z, 0 to 9 and '-', at most 64 characters.

$log = $argv[1] ?? '';
$portFile = $argv[2] ?? '';
if ($log === '' || $portFile === '') {
    fwrite(STDERR, "usage: php raw-server.php <log file> <port file>\n");
    exit(2);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen: {$errstr}\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
$port = substr($name, (int) strrpos($name, ':') + 1);
// Renamed into place, so a reader never sees a partly written port.
file_put_contents($portFile . '.tmp', $port);
rename($portFile . '.tmp', $portFile);

// Runs until the test stops it.
for (;;) {
    $connection = @stream_socket_accept($server, 60);
    if ($connection === false) {
        continue;
    }
    stream_set_timeout($connection, 5);
    $head = '';
    while (! str_contains($head, "\r\n\r\n") && strlen($head) < 65536) {
        $chunk = fread($connection, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $head .= $chunk;
    }
    $end = strpos($head, "\r\n\r\n");
    $lines = explode("\r\n", $end === false ? $head : substr($head, 0, $end));
    $requestLine = (string) array_shift($lines);
    file_put_contents($log, json_encode(['request' => $requestLine, 'headers' => $lines]) . "\n", FILE_APPEND | LOCK_EX);

    $target = explode(' ', $requestLine)[1] ?? '/';
    $setCookie = parse_url($target, PHP_URL_PATH) === '/set-cookie' ? "Set-Cookie: jar=from-response; Path=/\r\n" : '';
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    $values = array_filter($query, static fn (mixed $value): bool => is_string($value) && preg_match('/\A[a-z0-9-]{1,64}\z/', $value) === 1);
    if (isset($values['session'])) {
        $setCookie .= "Set-Cookie: sid={$values['session']}; Path=/\r\n";
    }
    $body = (string) json_encode(['status' => 'ok'] + array_intersect_key($values, ['echo' => true]));
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\n"
        . $setCookie . "Connection: close\r\n\r\n" . $body);
    fclose($connection);
}
