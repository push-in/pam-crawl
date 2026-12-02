<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** Arbitrary callable transform: #[Using([Formatter::class, 'slug'])] */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
final readonly class Using implements Transform
{
    /** @param callable-string|array{class-string, string} $callable */
    public function __construct(public string|array $callable)
    {
    }

    public function apply(mixed $value, Context $ctx): mixed
    {
        $callable = $this->callable;
        if (!is_callable($callable)) {
            throw new \BadFunctionCallException('#[Using] target is not callable: ' . json_encode($callable));
        }
        return $callable($value, $ctx);
    }
}
