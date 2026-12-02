<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

final class ExtractionFailed extends \RuntimeException
{
    public function __construct(public readonly string $class, public readonly string $field, string $reason)
    {
        parent::__construct("{$class}::\${$field}: {$reason}");
    }
}
