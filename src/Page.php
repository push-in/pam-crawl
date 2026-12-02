<?php

declare(strict_types=1);

namespace Pam\Crawl;

use Dom\Element;
use Dom\HTMLDocument;
use Pam\Crawl\Content\Bm25Filter;
use Pam\Crawl\Content\Filter;
use Pam\Crawl\Content\MainContentFilter;
use Pam\Crawl\Embedded\Hydration;
use Pam\Crawl\Extract\Extractor;
use Pam\Crawl\Fetch\Response;
use Pam\Crawl\Html\Analyzer;
use Pam\Crawl\Html\Cleaner;
use Pam\Crawl\Markdown\Converter;
use Pam\Crawl\Markdown\Markdown;
use Pam\Crawl\Pdf\PdfDocument;
use Pam\Crawl\Result\Certificate;
use Pam\Crawl\Result\Feed;
use Pam\Crawl\Result\Links;
use Pam\Crawl\Result\Media;
use Pam\Crawl\Result\Meta;
use Pam\Crawl\Result\Table;

/**
 * One crawled page. Everything derived from the HTML is computed lazily on
 * first access and memoized, so reading only `$page->links` never pays for
 * Markdown and reading only `$page->markdown` never builds the media list.
 */
final class Page implements \JsonSerializable
{
    public bool $ok { get => $this->response->ok() && $this->blockedReason === null; }
    /** Blocked by a bot challenge / WAF (see `$error` for the vendor). */
    public bool $blocked { get => $this->blockedReason !== null; }
    /** Client-rendered app shell: little HTML content; check `$embedded` for hydration data. */
    public bool $isShell { get => $this->shellCache ??= Html\Antibot::isShell($this->response); }
    public ?string $error {
        get => $this->response->error
            ?? $this->blockedReason
            ?? ($this->response->status >= 400 ? 'HTTP ' . $this->response->status : null);
    }
    public int $status { get => $this->response->status; }
    public string $url { get => $this->response->request->url; }
    public string $finalUrl { get => $this->response->url; }
    public string $html { get => $this->response->body; }
    /** @var array<string, list<string>> */
    public array $headers { get => $this->response->headers; }
    public int $depth { get => $this->response->request->depth; }
    public ?string $parent { get => $this->response->request->parent; }
    public bool $fromCache { get => $this->response->fromCache; }
    public float $elapsed { get => $this->response->elapsed; }

    public HTMLDocument $document { get => $this->doc ??= $this->parse(); }
    public string $baseUrl { get => $this->base ??= $this->resolveBase(); }
    public Meta $meta { get => $this->metaCache ??= Meta::fromDocument($this->document, $this->baseUrl); }
    public Links $links { get => $this->linksCache ??= $this->analyzer()->links(); }
    /** @var list<Media> */
    public array $images { get => $this->imagesCache ??= $this->analyzer()->images(); }
    /** @var list<Media> */
    public array $videos { get => $this->analyzer()->videos(); }
    /** @var list<Media> */
    public array $audios { get => $this->analyzer()->audios(); }
    /** @var list<Table> */
    public array $tables { get => $this->tablesCache ??= $this->analyzer()->tables(); }
    /** @var list<array<mixed>> */
    public array $jsonLd { get => $this->jsonLdCache ??= $this->analyzer()->jsonLd(); }
    /** @var array<string, mixed> Tier-1 hydration data (Next/Nuxt/Remix/Apollo/...) */
    public array $embedded { get => $this->embeddedCache ??= Hydration::extract($this->document); }

    /** Full-page Markdown (crawl4ai raw_markdown; `->withCitations`, `->references`). */
    public Markdown $markdown { get => $this->markdownCache ??= ($this->response->isHtml() ? $this->render($this->cleanRoot(), $this->options->filter) : $this->nonHtml()); }
    /** Main content only, boilerplate pruned (crawl4ai fit_markdown). */
    public Markdown $content { get => $this->contentCache ??= ($this->response->isHtml() ? $this->render($this->cleanRoot(), $this->options->filter ?? new MainContentFilter()) : $this->nonHtml()); }
    /** Decoded body when the response is JSON. */
    public mixed $json { get => $this->jsonCache ??= (str_contains($this->response->contentType(), 'json') || preg_match('/^\s*[\[{]/', substr($this->html, 0, 64)) ? json_decode($this->html, true) : null); }
    /** RSS/Atom feed when the response is one. */
    public ?Feed $feed { get => $this->feedChecked ? $this->feedCache : $this->parseFeed(); }
    /** PDF reader when the response is a downloaded PDF (text, pages, info, links, images). */
    public ?PdfDocument $pdf { get => $this->pdfCache ??= ($this->response->file !== null && (str_contains($this->response->contentType(), 'pdf') || str_ends_with(strtolower($this->response->file), '.pdf')) ? new PdfDocument($this->response->file) : null); }
    /** True when the HTML came from a JavaScript renderer. */
    public bool $rendered { get => isset($this->response->artifacts['renderer']); }
    /** PNG bytes when ->screenshot() was requested. */
    public ?string $screenshot { get => is_string($this->response->artifacts['screenshot'] ?? null) ? $this->response->artifacts['screenshot'] : null; }
    /** PDF bytes when ->capturePdf() was requested (parse with `PdfDocument::fromString`). */
    public ?string $pdfBytes { get => is_string($this->response->artifacts['pdf'] ?? null) ? $this->response->artifacts['pdf'] : null; }
    public ?string $mhtml { get => is_string($this->response->artifacts['mhtml'] ?? null) ? $this->response->artifacts['mhtml'] : null; }
    /** @var list<mixed> captured network events */
    public array $network { get => is_array($this->response->artifacts['network'] ?? null) ? array_values($this->response->artifacts['network']) : []; }
    /** @var list<mixed> captured console messages */
    public array $console { get => is_array($this->response->artifacts['console'] ?? null) ? array_values($this->response->artifacts['console']) : []; }
    /** @var list<mixed> return values of ->js() scripts */
    public array $jsResults { get => is_array($this->response->artifacts['js'] ?? null) ? array_values($this->response->artifacts['js']) : []; }
    /** Local path when the response was streamed to the downloads directory. */
    public ?string $file { get => $this->response->file; }
    /** TLS certificate (requires ->certificate() on the crawler; only on fresh connections). */
    public ?Certificate $certificate { get => $this->response->certificate !== null ? Certificate::fromPem($this->response->certificate) : null; }
    /** HTML after exclusions/cleanup (crawl4ai cleaned_html). */
    public string $cleanedHtml { get => \Pam\Crawl\Html\Dom::outerHtml(Cleaner::stripAttributes(\Pam\Crawl\Html\Dom::cloneElement($this->cleanRoot()), $this->options)); }
    /** Plain visible text of the cleaned page. */
    public string $text { get => trim(preg_replace('/\s+/u', ' ', $this->cleanRoot()->textContent ?? '') ?? ''); }
    /** 64-bit SimHash of the main content, for near-duplicate detection. */
    public int $simhash { get => $this->simhashCache ??= Text\SimHash::of($this->content->raw); }
    public int $wordCount { get => str_word_count($this->text) ?: count(preg_split('/\s+/u', $this->text) ?: []); }

    private ?HTMLDocument $doc = null;
    private ?string $base = null;
    private ?Meta $metaCache = null;
    private ?Links $linksCache = null;
    /** @var list<Media>|null */
    private ?array $imagesCache = null;
    /** @var list<Table>|null */
    private ?array $tablesCache = null;
    /** @var list<array<mixed>>|null */
    private ?array $jsonLdCache = null;
    /** @var array<string, mixed>|null */
    private ?array $embeddedCache = null;
    private ?Markdown $markdownCache = null;
    private ?Markdown $contentCache = null;
    private ?Element $cleanCache = null;
    private ?Analyzer $analyzerCache = null;
    private ?string $blockedReason = null;
    private mixed $jsonCache = null;
    private ?Feed $feedCache = null;
    private bool $feedChecked = false;
    private ?PdfDocument $pdfCache = null;
    private ?bool $shellCache = null;
    private ?int $simhashCache = null;
    private readonly Options $options;

    public function __construct(
        public readonly Response $response,
        Options $options = new Options(),
    ) {
        $this->options = $options;
        if ($response->error === null && ($response->status === 429 || ($response->body !== '' && $response->isHtml()))) {
            $this->blockedReason = Html\Antibot::detect($response);
        }
    }

    /**
     * Markdown focused on a query (BM25 over content blocks) or with a custom filter.
     */
    public function markdown(?string $focus = null, bool $citations = false, ?Filter $filter = null): string
    {
        $result = match (true) {
            $filter !== null => $this->render($this->cleanRoot(), $filter),
            $focus !== null && trim($focus) !== '' => $this->render($this->cleanRoot(), new Bm25Filter($focus)),
            default => $this->markdown,
        };
        return $citations ? $result->cited() : $result->raw;
    }

    /** @return list<Element> CSS selection on the original document */
    public function select(string $selector): array
    {
        return iterator_to_array($this->document->querySelectorAll($selector), false);
    }

    public function first(string $selector): ?Element
    {
        return $this->document->querySelector($selector);
    }

    /**
     * JSON APIs behind this page, found without running JavaScript (Next.js data routes,
     * Nuxt payloads, Gatsby page-data, WordPress REST, Shopify, endpoints mined from bundles).
     * Verified endpoints come first and carry their decoded `data`.
     * @return list<Discover\ApiEndpoint>
     */
    public function api(bool $verify = true): array
    {
        return (new Discover\ApiDiscovery($this->options))->discover($this, $verify);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     */
    public function extract(string $class): ?object
    {
        $object = Extractor::for($class)->one($this);
        return $object instanceof $class ? $object : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return list<T>
     */
    public function extractAll(string $class, ?string $each = null): array
    {
        $out = [];
        foreach (Extractor::for($class)->all($this, $each) as $object) {
            if ($object instanceof $class) {
                $out[] = $object;
            }
        }
        return $out;
    }

    /** Set by Crawler::dedupeContent(); duplicates are not yielded. */
    public private(set) bool $duplicate = false;

    public function markDuplicate(): void
    {
        $this->duplicate = true;
    }

    /** Release the DOM and derived caches (keeps the raw response). */
    public function free(): void
    {
        $this->doc = $this->cleanCache = null;
        $this->analyzerCache = null;
    }

    /** @return array<string, mixed> */
    public function toArray(bool $full = false): array
    {
        $data = [
            'url' => $this->url,
            'final_url' => $this->finalUrl,
            'status' => $this->status,
            'ok' => $this->ok,
            'error' => $this->error,
            'depth' => $this->depth,
            'from_cache' => $this->fromCache,
            'elapsed' => round($this->elapsed, 4),
        ];
        if (!$this->response->isHtml() || $this->response->body === '') {
            return $data + ['body' => $full ? $this->html : null];
        }
        $data += [
            'metadata' => $this->meta,
            'markdown' => $this->markdown->raw,
            'fit_markdown' => $this->content->raw,
            'links' => $this->links,
            'media' => ['images' => $this->images, 'videos' => $this->videos, 'audios' => $this->audios],
            'tables' => $this->tables,
            'json_ld' => $this->jsonLd,
        ];
        if ($full) {
            $data += [
                'html' => $this->html,
                'cleaned_html' => $this->cleanedHtml,
                'markdown_with_citations' => $this->markdown->withCitations,
                'references_markdown' => $this->markdown->references,
                'embedded' => $this->embedded,
                'response_headers' => $this->headers,
            ];
        }
        return $data;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private function parseFeed(): ?Feed
    {
        $this->feedChecked = true;
        $type = $this->response->contentType();
        if (str_contains($type, 'xml') || str_contains($type, 'rss') || str_contains($type, 'atom') || str_starts_with(ltrim($this->html), '<?xml')) {
            $this->feedCache = Feed::parse($this->html);
        }
        return $this->feedCache;
    }

    /** Markdown for JSON, feeds, XML and plain text responses. */
    private function nonHtml(): Markdown
    {
        if ($this->pdf !== null) {
            $md = $this->pdf->markdown();
            return new Markdown($md, $md, '');
        }
        if ($this->response->file !== null) {
            $md = '[' . basename($this->response->file) . '](' . $this->finalUrl . ')';
            return new Markdown($md, $md, '');
        }
        $body = $this->html;
        if ($this->feed !== null) {
            $md = $this->feed->toMarkdown();
        } elseif ($this->json !== null) {
            $md = "```json\n" . json_encode($this->json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n```\n";
        } elseif (str_contains($this->response->contentType(), 'xml')) {
            $md = "```xml\n" . trim($body) . "\n```\n";
        } else {
            $md = trim($body) . "\n";
        }
        return new Markdown($md, $md, '');
    }

    private function parse(): HTMLDocument
    {
        $body = $this->response->body;
        if ($body === '' || !$this->response->isHtml()) {
            return HTMLDocument::createEmpty();
        }
        $charset = $this->response->charset();
        try {
            return HTMLDocument::createFromString($body, LIBXML_NOERROR | LIBXML_COMPACT, $charset !== null && $charset !== 'UTF-8' ? $charset : null);
        } catch (\ValueError) {
            return HTMLDocument::createFromString($body, LIBXML_NOERROR | LIBXML_COMPACT);
        }
    }

    private function resolveBase(): string
    {
        $href = $this->document->querySelector('base[href]')?->getAttribute('href');
        return $href !== null && $href !== '' ? Html\Url::resolve($this->finalUrl, $href) : $this->finalUrl;
    }

    private function analyzer(): Analyzer
    {
        return $this->analyzerCache ??= new Analyzer($this->document, $this->baseUrl, $this->options, $this->scope());
    }

    /** Root restricted by `selector` (crawl4ai css_selector), applied to everything. */
    private function scope(): Element
    {
        $doc = $this->document;
        $root = $doc->body ?? $doc->documentElement;
        if ($root === null) {
            $root = $doc->createElement('body');
            $doc->appendChild($root);
        }
        if ($this->options->selector === null) {
            return $root;
        }
        $matches = iterator_to_array($doc->querySelectorAll($this->options->selector), false);
        if (count($matches) === 1) {
            return $matches[0];
        }
        $wrapper = $doc->createElement('div');
        foreach ($matches as $match) {
            $wrapper->appendChild($match->cloneNode(true));
        }
        return $wrapper;
    }

    /** Cleaned copy used for Markdown (crawl4ai target_elements / excluded_tags / excluded_selector). */
    private function cleanRoot(): Element
    {
        if ($this->cleanCache !== null) {
            return $this->cleanCache;
        }
        $scope = $this->scope();
        if ($this->options->target !== null) {
            $wrapper = $this->document->createElement('div');
            foreach ($scope->querySelectorAll($this->options->target) as $match) {
                $wrapper->appendChild($match->cloneNode(true));
            }
            $root = $wrapper;
        } else {
            $root = $scope->cloneNode(true);
        }
        \assert($root instanceof Element);
        return $this->cleanCache = Cleaner::clean($root, $this->options);
    }

    private function render(Element $root, ?Filter $filter): Markdown
    {
        $converter = new Converter($this->baseUrl, $this->options->includeImages, $this->options->includeLinks);
        if ($filter === null) {
            return $converter->convert($root);
        }
        return $converter->convert($filter->apply(\Pam\Crawl\Html\Dom::cloneElement($root), $this));
    }
}
