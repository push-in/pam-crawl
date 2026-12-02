<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Price text to integer cents ("R$ 1.299,90" -> 129990, "$1,299.90" -> 129990). */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Money implements Transform
{
    public function apply(mixed $value, Context $ctx): mixed
    {
        if ($value === null || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) round($value * 100);
        }
        $number = Number::parse((is_scalar($value) || $value instanceof \Stringable ? (string) $value : ''));
        return $number === null ? null : (int) round($number * 100);
    }
}
