<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Marker for attributes that transform a value. */
interface Transform
{
    public function apply(mixed $value, Context $ctx): mixed;
}
