<?php

declare(strict_types=1);

namespace Pam\Crawl\Content;

use Dom\Element;
use Pam\Crawl\Page;

/** Reduces a cleaned subtree to its relevant part (crawl4ai RelevantContentFilter). */
interface Filter
{
    /** Receives a private copy of the subtree; may mutate and return it, or return a new container. */
    public function apply(Element $root, Page $page): Element;
}
