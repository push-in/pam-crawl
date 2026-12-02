<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Parse a date in any common format into ISO-8601 (or a custom format). */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Date implements Transform
{
    public function __construct(public string $format = \DateTimeInterface::ATOM)
    {
    }

    public function apply(mixed $value, Context $ctx): mixed
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $ts = strtotime(trim($value));
        return $ts === false ? null : date($this->format, $ts);
    }
}
