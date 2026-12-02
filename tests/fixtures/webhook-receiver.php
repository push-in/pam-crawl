<?php

// Test receiver for ServerEndToEndTest: logs POSTed webhooks to $RECEIVER_LOG, serves a page on GET.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $entry = ['path' => $_SERVER['REQUEST_URI'], 'headers' => getallheaders(), 'body' => file_get_contents('php://input')];
    file_put_contents((string) getenv('RECEIVER_LOG'), json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    echo 'ok';
    return;
}
echo '<html><head><title>E2E</title></head><body><article><h1>End to end page</h1><p>This paragraph is long enough to be kept by the content filter in the end to end test.</p></article></body></html>';
