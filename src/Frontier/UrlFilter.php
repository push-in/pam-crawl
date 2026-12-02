<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

interface UrlFilter
{
    public function accepts(Candidate $c): bool;
}
