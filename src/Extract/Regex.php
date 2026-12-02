<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Regex over the value (or over the context text when used alone). */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class Regex implements Source, Transform
{
    public function __construct(public string $pattern, public int|string $group = 1)
    {
    }

    public function apply(mixed $value, Context $ctx): mixed
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(fn ($v) => $this->apply($v, $ctx), $value), static fn ($v) => $v !== null));
        }
        if ($value === null) {
            return null;
        }
        $pattern = @preg_match($this->pattern, '') === false ? '~' . str_replace('~', '\~', $this->pattern) . '~u' : $this->pattern;
        return preg_match($pattern, (is_scalar($value) || $value instanceof \Stringable ? (string) $value : ''), $m) ? ($m[$this->group] ?? $m[0]) : null;
    }
}
