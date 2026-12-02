# Extraction

[← Back to README](../README.md)

## Typed extraction

```php
use Pam\Crawl\Crawl;
use Pam\Crawl\Extract\{Absolute, Css, Item};

#[Item('tr.athing')]
final class Story
{
    public function __construct(
        #[Css('.titleline > a')] public string $title,
        #[Css('.titleline > a', attr: 'href'), Absolute] public string $url,
        #[Css('.rank')] public ?string $rank = null,
    ) {}
}

$stories = Crawl::url('https://news.ycombinator.com/')->get()->extractAll(Story::class);
```

Several attributes on one property form a fallback chain, e.g.
`#[Css('.price'), JsonLd('offers.price', type: 'Product'), Money] public int $priceCents`.

## C4A-Script

crawl4ai's browser-automation DSL compiles to the same JavaScript crawl4ai generates and
runs in the renderer (`pushinbr/pam-crawl-browser`):

```php
$page = Crawl::url('https://example.com/login')->script(<<<'C4A'
    PROC login
      SET `#user` $user
      SET `#pass` "hunter2"
      CLICK `button[type=submit]`
    ENDPROC
    SETVAR user = "me@example.com"
    IF (EXISTS `.cookie-banner`) THEN CLICK `.accept`
    WAIT `#user` 10
    login
    REPEAT (SCROLL DOWN 500, 3)
    C4A)->get();
```

Commands: `GO RELOAD BACK FORWARD WAIT CLICK DOUBLE_CLICK RIGHT_CLICK MOVE DRAG SCROLL TYPE
CLEAR SET PRESS KEY_DOWN KEY_UP EVAL SETVAR IF/THEN/ELSE (EXISTS, NOT, `js`) REPEAT
PROC/ENDPROC USE "file.c4a"` and `#` comments. `Pam\Crawl\Script\C4a::compile($script)`
never throws: it returns `success`, `jsCode` and crawl4ai-style errors (codes E001-E006/E999,
line, column, source line, suggestions; `formattedMessage()` for terminals). `->script()`
throws `Script\CompileError` with the same details.

## Crawler Hub

```php
use Pam\Crawl\Hub\{AsCrawler, Crawler, Hub};

$article = Hub::get('article')->run('https://blog.example.com/post');
// title, author(s), published/modified (ISO 8601), description, image, site_name, keywords,
// body (main content as Markdown), word_count, sources (json-ld | og | meta | page per field)

#[AsCrawler('docs', description: 'Docs page as Markdown')]
final class DocsCrawler implements Crawler
{
    public function run(string $url, array $options = []): array
    {
        return ['markdown' => Crawl::url($url)->get()->content->raw];
    }
}
Hub::names();   // ['article', 'docs', ...]: built-ins plus every loaded #[AsCrawler] class
```

## crawl4ai JSON schemas

Schemas written for crawl4ai's `JsonCssExtractionStrategy` / `JsonXPathExtractionStrategy`
work unchanged — CSS and XPath can even be mixed:

```php
use Pam\Crawl\Extract\Schema;

$schema = Schema::fromArray([
    'name' => 'Quotes',
    'baseSelector' => 'div.quote',
    'fields' => [
        ['name' => 'text',   'selector' => 'span.text',  'type' => 'text'],
        ['name' => 'author', 'selector' => 'small.author', 'type' => 'text'],
        ['name' => 'tags',   'selector' => 'a.tag', 'type' => 'list', 'fields' => [
            ['name' => 'tag', 'type' => 'text'],
        ]],
    ],
]);

$rows = $schema->extract(Crawl::url('https://quotes.toscrape.com/')->get());
echo $schema->toPhpClass('App\\Quote');   // the same schema as a typed DTO with attributes
```

## Regex extraction

The full crawl4ai pattern library (emails, phones, URLs, IPs, UUIDs, currencies, dates,
postal codes, IBANs, hashtags…) plus your own patterns:

```php
use Pam\Crawl\Extract\RegexExtractor;

$hits = (new RegexExtractor(RegexExtractor::EMAIL | RegexExtractor::URL))->extract($page);
// [['url' => ..., 'label' => 'email', 'value' => 'hello@example.com', 'span' => [10, 27]], ...]
```

## Chunking

`Pam\Crawl\Chunk\{Identity, Regex, Sentence, TopicSegmentation, FixedLengthWord, SlidingWindow, OverlappingWindow}`
all implement `Chunker::chunk(string): list<string>`; `Merge::chunks()` packs pieces into
token-bounded windows with overlap for LLM calls.
