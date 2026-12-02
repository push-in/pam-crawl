<?php

declare(strict_types=1);

namespace Pam\Crawl\Tests\Unit\Llm;

use Pam\Crawl\Extract\Css;
use Pam\Crawl\Extract\Each;
use Pam\Crawl\Extract\Item;

final readonly class LearnedProduct
{
    public function __construct(
        public string $title,
        public ?float $price = null,
        public ?string $url = null,
    ) {
    }
}

#[Item('div.card')]
final readonly class PartialProduct
{
    public function __construct(
        public string $title,
        #[Css('.price')]
        public ?string $price = null,
    ) {
    }
}

final readonly class Seller
{
    public function __construct(public string $name, public ?float $rating = null)
    {
    }
}

final readonly class Offer
{
    /** @param list<Seller> $sellers */
    public function __construct(
        public string $productName,
        public int $priceCents,
        public bool $inStock,
        public ?Seller $mainSeller = null,
        #[Each(Seller::class)]
        public array $sellers = [],
    ) {
    }
}
