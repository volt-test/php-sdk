<?php

// Each request is logged as "request: METHOD TARGET" on stderr, which LocalServer writes to its log file.
file_put_contents('php://stderr', sprintf(
    "request: %s %s\n",
    is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : '-',
    is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '-'
));

$path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);

// /redirect answers 302 to /ok. /hops/<n> (n from 1 to 20) answers 302 to /hops/<n-1>, so a
// request to /hops/3 needs 3 redirects to reach /hops/0, which answers 200 like any other path.
if ($path === '/redirect') {
    header('Location: /ok', true, 302);

    return;
}
if (is_string($path) && preg_match('#^/hops/([1-9]|1[0-9]|20)$#', $path, $hop) === 1) {
    header('Location: /hops/' . ((int) $hop[1] - 1), true, 302);

    return;
}

// /status/<code> answers that status (200 to 599) with an empty body.
if (is_string($path) && preg_match('#^/status/([2-5][0-9]{2})$#', $path, $status) === 1) {
    http_response_code((int) $status[1]);

    return;
}

// /bytes/<n> answers n bytes, and says so before it sends them.
if (is_string($path) && preg_match('#^/bytes/([0-9]{1,8})$#', $path, $bytes) === 1) {
    header('Content-Length: ' . $bytes[1]);
    echo str_repeat('x', (int) $bytes[1]);

    return;
}

// /slow?ms=<n>&mark=<name> touches <temp dir>/volt-test-slow-<name> (when given), then answers
// after n ms (at most 30 s). Every other path answers at once.
// Any path with ?echo=<value> also returns the value as "echo", for a step to extract.
if ($path === '/slow') {
    $mark = $_GET['mark'] ?? null;
    if (is_string($mark) && preg_match('/^[a-z0-9-]{1,64}$/', $mark) === 1) {
        touch(sys_get_temp_dir() . '/volt-test-slow-' . $mark);
    }
    $ms = $_GET['ms'] ?? null;
    usleep(min(30000, max(0, is_string($ms) ? (int) $ms : 0)) * 1000);
}

// /multipart logs "multipart: <JSON>" with the form fields and, per file part, its file name,
// content type, size and SHA-256. /binary-body logs "binary-body: <JSON>" with the body's
// Content-Type, size and SHA-256. /binary-response answers bytes that are not valid UTF-8, with
// the ASCII marker VTBINARY among them.
if ($path === '/multipart') {
    $files = [];
    foreach ($_FILES as $name => $file) {
        if (! is_array($file)) {
            continue;
        }
        $tmp = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        $files[$name] = [
            'filename' => $file['name'] ?? null,
            'content_type' => $file['type'] ?? null,
            'size' => $tmp !== '' ? filesize($tmp) : null,
            'sha256' => $tmp !== '' ? hash_file('sha256', $tmp) : null,
        ];
    }
    file_put_contents('php://stderr', 'multipart: ' . json_encode(['fields' => $_POST, 'files' => $files]) . "\n");
}
if ($path === '/binary-body') {
    $body = (string) file_get_contents('php://input');
    file_put_contents('php://stderr', 'binary-body: ' . json_encode([
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'size' => strlen($body),
        'sha256' => hash('sha256', $body),
    ]) . "\n");
}
if ($path === '/binary-response') {
    header('Content-Type: image/png');
    echo "\x89PNG\r\n\x1a\n\x00\xff\xfeVTBINARY\xc3\x28\x00";

    return;
}

// /list?ids=<a,b,c> returns one item per id, {"items":[{"id":"a"},...]}, and no item without ids.
// /poll?call=<n>&ready=<m> returns "state":"ready" when the call number n + 1 is a multiple of m,
// else "pending", so a client that counts its calls from 0 finds every m-th one ready.
if ($path === '/list') {
    $ids = $_GET['ids'] ?? null;
    header('Content-Type: application/json');
    echo json_encode(['items' => array_map(
        static fn (string $id): array => ['id' => $id],
        is_string($ids) && $ids !== '' ? explode(',', $ids) : []
    )]);

    return;
}

$response = ['status' => 'ok'];
if ($path === '/poll') {
    $call = $_GET['call'] ?? null;
    $ready = $_GET['ready'] ?? null;
    $response['state'] = is_string($call) && is_string($ready) && (int) $ready > 0 && ((int) $call + 1) % (int) $ready === 0 ? 'ready' : 'pending';
}
$echo = $_GET['echo'] ?? null;
if (is_string($echo) && preg_match('/^[a-z0-9-]{1,64}$/', $echo) === 1) {
    $response['echo'] = $echo;
}

header('Content-Type: application/json');
echo json_encode($response);
