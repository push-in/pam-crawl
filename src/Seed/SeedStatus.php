<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/** crawl4ai seeder status strings. */
enum SeedStatus: string
{
    /** answered 2xx/3xx (head extraction or live check) */
    case Valid = 'valid';
    /** network error or 4xx/5xx */
    case NotValid = 'not_valid';
    /** not checked (no head extraction, no live check) */
    case Unknown = 'unknown';
}
