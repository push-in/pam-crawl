<?php

/**
 * pam-crawl HTTP API (crawl4ai-compatible).
 *
 *   pam server.php                                         # PAM, one worker on 127.0.0.1:11235
 *   CRAWL_API_TOKEN=secret pam start server.php --workers 4  # PAM cluster
 *   php -S 127.0.0.1:11235 server.php                      # plain PHP (development)
 *   PHP-FPM: use this file as the front controller
 */

declare(strict_types=1);

foreach ([__DIR__ . '/vendor/autoload.php', __DIR__ . '/../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

if (Pam\Crawl\Server\Bootstrap::onPam()) {
    Pam\Crawl\Server\Bootstrap::serve();
} elseif (PHP_SAPI === 'cli') {
    fwrite(STDERR, "Run it with `pam server.php`, or on plain PHP with `php -S 127.0.0.1:11235 server.php`.\n");
    exit(1);
} else {
    Pam\Crawl\Server\Bootstrap::handleGlobals();
}
