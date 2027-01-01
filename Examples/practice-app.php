<?php

// The VoltTest practice app: a small shop to try the guides on. It needs no database.
// Start it with: php -S 127.0.0.1:8000 practice-app.php

// Only for PHP's built-in server. On a real website, this file answers 404.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit("Start it with: php -S 127.0.0.1:8000 practice-app.php\n");
}

$method = $_SERVER['REQUEST_METHOD'];
$path = strtok($_SERVER['REQUEST_URI'], '?');
$input = $_POST ?: (array) json_decode(file_get_contents('php://input'), true);

$products = [];
foreach (['Desk lamp', 'Office chair', 'Bookshelf', 'Wall clock', 'Floor mat', 'Coat rack'] as $i => $title) {
    $products[$i + 1] = ['id' => $i + 1, 'title' => $title];
}

// The few things the app has to remember are in the temp folder of your system.
define('FOLDER', sys_get_temp_dir() . '/volttest-practice-app');
is_dir(FOLDER) || mkdir(FOLDER);

// Sends a text as HTML or an array as JSON, and ends the script.
function send(string|array $body, int $status = 200): never
{
    http_response_code($status);
    if (is_array($body)) {
        header('Content-Type: application/json');
        $body = json_encode($body);
    }
    exit($body);
}

function redirect(string $address): never
{
    header("Location: $address");
    exit;
}

// How often something came, this time included. After 2 seconds without it, the count starts
// again. So a test gets the same answers, however many tests ran before it.
function countOf(string $what): int
{
    $file = FOLDER . '/counts.json';
    $counts = is_file($file) ? (array) json_decode(file_get_contents($file), true) : [];
    $counts = array_filter($counts, fn ($count) => microtime(true) - $count['last'] < 2);
    $counts[$what] = ['times' => ($counts[$what]['times'] ?? 0) + 1, 'last' => microtime(true)];
    file_put_contents($file, json_encode($counts));

    return $counts[$what]['times'];
}

// ---------- Problems ----------

// Any address with ?wait=700 at the end answers 700 milliseconds later.
usleep(1000 * max(0, (int) ($_GET['wait'] ?? 0)));

if ($path === '/broken' || ($path === '/offers' && countOf('offers') % 200 === 0)) {
    send('Something went wrong', 500); // /broken fails every time, /offers every 200th time.
}
if ($path === '/wrong') {
    send('Sorry, something went wrong'); // Not the page you want, but the status is 200.
}
if ($path === '/bestsellers' && countOf('bestsellers') % 10 === 0) {
    usleep(150_000); // Every 10th request is slow.
}
if ($path === '/loop') {
    redirect('/loop');
}

// ---------- Pages ----------

$pages = [
    '/' => 'Welcome to the shop',
    '/offers' => 'Offers of the day',
    '/bestsellers' => 'Bestsellers',
    '/search' => 'Results for ' . htmlspecialchars($_GET['q'] ?? ''),
    '/checkout' => 'Thank you for your order',
    '/thank-you' => 'Thank you for your message',
    '/admin/orders' => 'All orders',
];
foreach ($products as $id => $product) {
    $pages["/products/$id"] = $product['title'];
    $pages["/products/$id/reviews"] = "Reviews: $product[title]";
}
if (isset($pages[$path])) {
    send("<h1>$pages[$path]</h1>");
}

// ---------- Forms with a CSRF token, and pages behind a login ----------

// The accounts are user1@example.com with password1, user2@example.com with password2, and so on.
// $login is the number of the account when email and password are right.
preg_match('/^user(\d+)@example\.com$/', $input['email'] ?? '', $found);
$login = $found && ($input['password'] ?? '') === "password$found[1]" ? $found[1] : null;

// $user is the number of the user who is logged in: with a token of /api/login, or a session.
sscanf($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer token-%d', $user);

$forms = [
    '/contact' => '<h1>Contact</h1><input name="message"><button>Send</button>',
    '/login' => '<h1>Log in</h1><input name="email"><input name="password" type="password"><button>Log in</button>',
];
if (isset($forms[$path]) || $path === '/account' || $path === '/orders') {
    session_start(['save_path' => FOLDER]);
    $user ??= $_SESSION['user'] ?? null;
    $token = $_SESSION['token'] ??= bin2hex(random_bytes(16));

    if ($method === 'POST' && ($input['_token'] ?? '') !== $token) {
        send('Page expired', 419); // The status Laravel uses for a wrong CSRF token.
    }
    // A form with a mistake leads back to itself, as in many apps.
    if ($path === '/contact' && $method === 'POST') {
        redirect(empty($input['message']) ? '/contact' : '/thank-you');
    }
    if ($path === '/login' && $method === 'POST') {
        session_regenerate_id(true);
        $_SESSION['user'] = $login;
        redirect($login ? '/account' : '/login');
    }
    if (isset($forms[$path])) {
        send("<form method=\"post\"><input type=\"hidden\" name=\"_token\" value=\"$token\">$forms[$path]</form>");
    }
    $user || redirect("/login?next=$path");
    send($path === '/orders' ? '<h1>Your orders</h1>' : "<h1>Your account</h1><p>user$user@example.com</p>");
}

// ---------- API ----------

if ($path === '/api/login') {
    $login ? send(['token' => "token-$login"]) : send(['error' => 'Wrong email or password'], 401);
}
if ($path === '/api/account') {
    $user ? send(['email' => "user$user@example.com"]) : send(['error' => 'Please log in'], 401);
}

// An order isn't saved: its id contains it. An id that the test sends is refused the second time.
if ($path === '/api/orders' && $method === 'POST') {
    if (isset($input['id']) && countOf("order $input[id]") > 1) {
        send(['error' => 'This order already exists'], 409);
    }
    $order = ['customer' => $input['customer'] ?? 'Guest', 'quantity' => $input['quantity'] ?? 1];
    send(['id' => $input['id'] ?? bin2hex(json_encode($order))], 201);
}
if (preg_match('#^/api/orders/((?:[0-9a-f]{2})+)$#', $path, $found)) {
    $order = json_decode(hex2bin($found[1]), true);
    is_array($order) && send($order);
}

// The list has 3 pages with 2 products each. Page 4 is empty.
if ($path === '/api/products' && $method === 'GET') {
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $items = array_chunk($products, 2)[$page - 1] ?? [];
    send(['items' => $items, 'has_more' => $page < 3, 'next_page' => $page < 3 ? $page + 1 : null]);
}

// A product that a test creates is a file until the test deletes it. The terminal shows both.
if ($path === '/api/products') {
    $id = uniqid();
    file_put_contents(FOLDER . "/product-$id.json", json_encode(['id' => $id] + $input));
    file_put_contents('php://stderr', "created product $id\n");
    send(['id' => $id], 201);
}
if (preg_match('#^/api/products/(\w+)$#', $path, $found)) {
    $id = $found[1];
    $file = FOLDER . "/product-$id.json";
    if ($method === 'DELETE' && is_file($file)) {
        unlink($file);
        file_put_contents('php://stderr', "deleted product $id\n");
        send('', 204);
    }
    $product = $products[$id] ?? (is_file($file) ? json_decode(file_get_contents($file), true) : null);
    $method === 'GET' && $product && send($product);
}
if ($path === '/graphql') {
    $product = $products[$input['variables']['id'] ?? 0] ?? null;
    $product && send(['data' => ['product' => $product]]);
    send(['data' => null, 'errors' => [['message' => 'Product not found']]]); // Also with status 200.
}

// An export is ready 3 seconds after its start. Its id is the time it started.
if ($path === '/api/exports') {
    send(['id' => (string) microtime(true)], 202);
}
if (preg_match('#^/(api/exports|files)/([\d.]+)$#', $path, $found)) {
    $isReady = microtime(true) - (float) $found[2] >= 3;
    $found[1] === 'api/exports' && send(['status' => $isReady ? 'ready' : 'pending']);
    $isReady && send(['orders' => 2]);
}

// Two forms that answer with what the app got, and two downloads: 200 KB and 3 MB.
if ($path === '/newsletter' || $path === '/import') {
    send(['fields' => $_POST, 'files' => $_FILES], 201);
}
if ($path === '/price-list.pdf' || $path === '/catalog.pdf') {
    header('Content-Type: application/pdf');
    send('%PDF-1.7 ' . str_repeat('x', $path === '/catalog.pdf' ? 3_000_000 : 200_000));
}

send('Not found', 404);
