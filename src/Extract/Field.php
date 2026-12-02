<?php

declare(strict_types=1);

namespace Pam\Crawl\Extract;

/** @internal compiled plan for one property */
final readonly class Field
{
    /**
     * @param list<Source> $sources
     * @param list<Transform> $transforms
     * @param ?class-string $objectClass nested object (single)
     * @param ?class-string $eachClass nested objects (list)
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public bool $hasDefault,
        public mixed $default,
        public array $sources,
        public array $transforms,
        public ?string $objectClass,
        public ?string $eachClass,
    ) {
    }
}
