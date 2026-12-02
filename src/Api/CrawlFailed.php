<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

/** The target page could not be fetched (network error, HTTP error, anti-bot wall). */
final class CrawlFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
