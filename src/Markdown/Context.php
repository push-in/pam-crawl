<?php

declare(strict_types=1);

namespace Pam\Crawl\Markdown;

/** @internal rendering state passed down the DOM walk */
final readonly class Context
{
    public function __construct(
        public bool $pre = false,
        public bool $code = false,
        public bool $inLink = false,
        public bool $inline = false,
        public int $listDepth = 0,
    ) {
    }

    public function withCode(): self
    {
        return new self($this->pre, true, $this->inLink, $this->inline, $this->listDepth);
    }

    public function inLinkContext(): self
    {
        return new self($this->pre, $this->code, true, $this->inline, $this->listDepth);
    }

    public function inline(): self
    {
        return new self($this->pre, $this->code, $this->inLink, true, $this->listDepth);
    }

    public function deeper(): self
    {
        return new self($this->pre, $this->code, $this->inLink, $this->inline, $this->listDepth + 1);
    }
}
