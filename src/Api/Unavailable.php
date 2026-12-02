<?php

declare(strict_types=1);

namespace Pam\Crawl\Api;

/** An optional module (LLM, schema, seeder...) is not installed; maps to HTTP 501. */
final class Unavailable extends \RuntimeException
{
}
