<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf\Parser;

/** @internal A leaf of the page tree with its inherited attributes resolved. */
final class Page
{
    /** @param array{0: float, 1: float, 2: float, 3: float} $mediaBox */
    public function __construct(
        public readonly Dict $dict,
        public readonly ?Dict $resources,
        public readonly array $mediaBox,
        public readonly int $rotate,
        public readonly int $num,
    ) {
    }

    public function width(): float
    {
        return abs($this->mediaBox[2] - $this->mediaBox[0]);
    }

    public function height(): float
    {
        return abs($this->mediaBox[3] - $this->mediaBox[1]);
    }
}
