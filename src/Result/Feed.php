<?php

declare(strict_types=1);

namespace Pam\Crawl\Result;

/** RSS 2.0 / Atom / RDF feed parsed into items. */
final readonly class Feed implements \JsonSerializable
{
    /** @param list<array{title: string, link: string, date: string, summary: string, id: string}> $items */
    public function __construct(public string $title, public string $link, public array $items)
    {
    }

    public static function parse(string $xml): ?self
    {
        if (!preg_match('/<(rss|feed|rdf:RDF)[\s>]/i', substr($xml, 0, 4096))) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, options: LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            return null;
        }
        $items = [];
        $clean = static fn (mixed $v): string => trim(html_entity_decode(strip_tags(is_scalar($v) || $v instanceof \Stringable ? (string) $v : ''), ENT_QUOTES | ENT_HTML5));
        if ($doc->getName() === 'feed') { // Atom
            foreach ($doc->entry as $entry) {
                $link = '';
                foreach ($entry->link as $l) {
                    if ((string) $l['rel'] === '' || (string) $l['rel'] === 'alternate') {
                        $link = (string) $l['href'];
                        break;
                    }
                }
                $items[] = ['title' => $clean($entry->title), 'link' => $link, 'date' => (string) ($entry->updated ?? $entry->published),
                    'summary' => mb_substr($clean($entry->summary ?? $entry->content), 0, 500), 'id' => (string) $entry->id];
            }
            $feedLink = '';
            foreach ($doc->link as $l) {
                if ((string) $l['rel'] === '' || (string) $l['rel'] === 'alternate') {
                    $feedLink = (string) $l['href'];
                }
            }
            return new self($clean($doc->title), $feedLink, $items);
        }
        $channel = $doc->channel ?? $doc;
        $nodes = $doc->channel->item ?? null;
        if ($nodes === null || count($nodes) === 0) {
            $nodes = $doc->item; // RSS 1.0 / RDF
        }
        foreach ($nodes ?? [] as $item) {
            $dc = $item->children('http://purl.org/dc/elements/1.1/');
            $items[] = ['title' => $clean($item->title), 'link' => trim((string) $item->link), 'date' => (string) ($item->pubDate ?: $dc->date),
                'summary' => mb_substr($clean($item->description), 0, 500), 'id' => (string) ($item->guid ?: $item->link)];
        }
        return new self($clean($channel->title), trim((string) $channel->link), $items);
    }

    public function toMarkdown(): string
    {
        $lines = ['# ' . ($this->title !== '' ? $this->title : 'Feed'), ''];
        foreach ($this->items as $item) {
            $lines[] = '- ' . ($item['link'] !== '' ? '[' . $item['title'] . '](' . $item['link'] . ')' : $item['title']) . ($item['date'] !== '' ? ' — ' . $item['date'] : '');
            if ($item['summary'] !== '') {
                $lines[] = '  ' . preg_replace('/\s+/', ' ', $item['summary']);
            }
        }
        return implode("\n", $lines) . "\n";
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
