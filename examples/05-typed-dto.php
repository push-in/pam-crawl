<?php

/**
 * 05 - Typed extraction into PHP objects with attributes: #[Item], #[Css], fallback
 *      chains, #[Money], #[Regex], #[Absolute], plus a page-level DTO.
 *
 * Run:      pam examples/05-typed-dto.php
 * Expected: the 20 books on the first catalogue page as typed Book objects
 *           (price in integer cents, rating as a word, absolute URL), and a summary.
 */

declare(strict_types=1);

require is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../autoload.php';

use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\Absolute;
use Pam\Crawl\Extract\Css;
use Pam\Crawl\Extract\Item;
use Pam\Crawl\Extract\Lower;
use Pam\Crawl\Extract\Money;
use Pam\Crawl\Extract\PageValue;
use Pam\Crawl\Extract\Regex;
use Pam\Crawl\Extract\Trim;

/** One object per `article.product_pod` on the page. */
#[Item('article.product_pod')]
final readonly class Book
{
    public function __construct(
        // fallback chain: the full title lives in the title attribute; the link text is a short fallback
        #[Css('h3 a', attr: 'title'), Css('h3 a')] public string $title,
        #[Css('.price_color'), Money] public int $priceCents,            // "£51.77" -> 5177
        #[Css('p.star-rating', attr: 'class'), Regex('star-rating\s+(\w+)'), Lower] public string $rating,
        #[Css('.availability'), Trim] public string $availability,
        #[Css('h3 a', attr: 'href'), Absolute] public string $url,       // relative -> absolute
        #[Css('.thumbnail', attr: 'src'), Absolute] public ?string $image = null,
    ) {
    }
}

/** One object per page. */
final readonly class Catalogue
{
    public function __construct(
        #[PageValue('title')] public string $title,
        #[Css('form.form-horizontal strong')] public string $results,
        #[Css('li.current'), Trim] public ?string $pagination = null,
    ) {
    }
}

$started = microtime(true);
$page = Crawl::url('https://books.toscrape.com/catalogue/page-1.html')->get();

$catalogue = $page->extract(Catalogue::class);
$books = $page->extractAll(Book::class);

printf("%s: %s books in total, %s\n\n", $catalogue?->title, $catalogue?->results, $catalogue?->pagination);
foreach ($books as $book) {
    printf("£%6.2f  %-5s  %-8s  %s\n", $book->priceCents / 100, $book->rating, $book->availability, mb_strimwidth($book->title, 0, 55, '...'));
}

$average = array_sum(array_map(static fn (Book $b): int => $b->priceCents, $books)) / max(1, count($books)) / 100;
printf("\n%d books, average £%.2f, first URL %s (%.1f s)\n", count($books), $average, $books[0]->url ?? '-', microtime(true) - $started);
