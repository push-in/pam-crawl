<?php

declare(strict_types=1);

// Router for GuardPinningTest under `php -S`: pages that echo what reached them, and redirects.
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/redirect') {
    usleep(1000 * (int) ($_GET['sleep'] ?? 0));
    http_response_code((int) ($_GET['status'] ?? 302));
    header('Location: ' . (string) ($_GET['to'] ?? '/page'));
    header('Content-Type: text/html');
    echo '<html><body>moved</body></html>';
    return true;
}
if ($path === '/links') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<html><head><title>links</title></head><body>';
    foreach ((array) ($_GET['to'] ?? []) as $to) {
        echo '<a href="', htmlspecialchars((string) $to), '">link</a> ';
    }
    echo '</body></html>';
    return true;
}
header('Content-Type: text/html; charset=utf-8');
echo '<html><head><title>page</title></head><body>', htmlspecialchars(json_encode([
    'host' => $_SERVER['HTTP_HOST'] ?? '',
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'authorization' => isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['PHP_AUTH_USER']),
    'cookie' => isset($_SERVER['HTTP_COOKIE']),
    'body' => file_get_contents('php://input'),
], JSON_THROW_ON_ERROR)), '</body></html>';
return true;
