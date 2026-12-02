<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

use Dom\Node;
use Pam\Crawl\Page;

/** Where a value is being extracted: the page and the current element scope. */
final readonly class Context
{
    public function __construct(
        public Page $page,
        public Node $node,
        public string $baseUrl,
    ) {
    }

    public function at(Node $node): self
    {
        return new self($this->page, $node, $this->baseUrl);
    }
}
