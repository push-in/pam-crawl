<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

/** Higher score = crawl sooner (best-first) / keep when over capacity. */
interface Scorer
{
    public function score(Candidate $c): float;
}
