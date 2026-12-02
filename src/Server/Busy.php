<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

/** Capacity reached (running jobs); maps to HTTP 429. */
final class Busy extends \RuntimeException
{
}
