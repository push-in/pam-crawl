<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

enum Scope: int
{
    case Host = 1;      // same host only (default)
    case Domain = 2;    // same registrable domain, any subdomain
    case Anywhere = 3;  // follow external links too (crawl4ai include_external)
}
