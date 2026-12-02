<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

use Pam\Crawl\Fetch\Fetcher;
use Pam\Crawl\Fetch\IterableSource;
use Pam\Crawl\Html\Url;
use Pam\Crawl\Options;

/**
 * Sitemap discovery: robots.txt "Sitemap:" lines, /sitemap.xml and /sitemap_index.xml,
 * nested indexes (depth <= 5, <= 10 000 files), gzip (50 MB cap), plain-text
 * sitemaps, <lastmod>. URLs stream out lazily.
 */
final class Sitemap
{
    public const int MAX_DEPTH = 5;
    public const int MAX_FILES = 10_000;
    public const int MAX_BYTES = 50 * 1024 * 1024;

    /** @return \Generator<int, string> */
    public static function urls(string $site, Options $options, int $limit = 50_000): \Generator
    {
        foreach (self::entries($site, $options, $limit) as $entry) {
            yield $entry['loc'];
        }
    }

    /** @return \Generator<int, array{loc: string, lastmod: ?string}> */
    public static function entries(string $site, Options $options, int $limit = 50_000): \Generator
    {
        $parts = parse_url($site);
        if (!is_array($parts) || !isset($parts['host'])) {
            return;
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $fetcher = new Fetcher($options->with(['acceptTypes' => [], 'respectRobots' => false, 'cachePath' => null]));

        $candidates = [];
        foreach ($fetcher->run(new IterableSource([$origin . '/robots.txt'])) as $response) {
            if ($response->ok()) {
                $candidates = self::fromRobots($response->body);
            }
        }
        if ($candidates === []) {
            $candidates = [$origin . '/sitemap.xml', $origin . '/sitemap_index.xml'];
        }
        yield from self::walk($candidates, $options, $limit);
    }

    /**
     * Stream entries from known sitemap (or sitemap index) URLs.
     * @param list<string> $sitemaps
     * @return \Generator<int, array{loc: string, lastmod: ?string}>
     */
    public static function walk(array $sitemaps, Options $options, int $limit = 50_000): \Generator
    {
        $fetcher = new Fetcher($options->with([
            'acceptTypes' => [], 'respectRobots' => false, 'cachePath' => null, 'maxBytes' => max($options->maxBytes, self::MAX_BYTES),
        ]));
        $sitemaps = array_values(array_unique($sitemaps));
        $seen = array_fill_keys($sitemaps, true);
        $emitted = 0;
        $queue = array_map(static fn (string $u): array => [$u, 0], $sitemaps);
        $files = 0;
        while ($queue !== [] && $emitted < $limit && $files < self::MAX_FILES) {
            $batch = array_splice($queue, 0, 8);
            $depths = [];
            foreach ($batch as [$url, $depth]) {
                $depths[$url] = $depth;
            }
            foreach ($fetcher->run(new IterableSource(array_keys($depths))) as $response) {
                ++$files;
                if (!$response->ok()) {
                    continue;
                }
                $xml = $response->body;
                if (str_starts_with($xml, "\x1f\x8b")) {
                    $xml = (string) @gzdecode($xml, self::MAX_BYTES);
                }
                $depth = $depths[$response->request->url] ?? 0;
                foreach (self::parse($xml) as [$kind, $loc, $lastmod]) {
                    $loc = self::cleanLoc($response->url, $loc);
                    if ($loc === null) {
                        continue;
                    }
                    if ($kind === 'sitemap') {
                        if ($depth < self::MAX_DEPTH && !isset($seen[$loc])) {
                            $seen[$loc] = true;
                            $queue[] = [$loc, $depth + 1];
                        }
                        continue;
                    }
                    if (isset($seen[$loc])) {
                        continue;
                    }
                    $seen[$loc] = true;
                    yield ['loc' => $loc, 'lastmod' => $lastmod];
                    if (++$emitted >= $limit) {
                        return;
                    }
                }
            }
        }
    }

    /** @return list<string> "Sitemap:" URLs declared in a robots.txt body */
    public static function fromRobots(string $robots): array
    {
        if (!preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', $robots, $m)) {
            return [];
        }
        return array_values(array_unique($m[1]));
    }

    /** Most recent <lastmod> of a sitemap document (crawl4ai _parse_sitemap_lastmod), or null. */
    public static function latestLastmod(string $xml): ?string
    {
        $latest = null;
        foreach (self::parse($xml) as [, , $lastmod]) {
            if ($lastmod !== null && $lastmod !== '' && ($latest === null || strcmp($lastmod, $latest) > 0)) {
                $latest = $lastmod;
            }
        }
        return $latest;
    }

    /** @return \Generator<int, array{string, string, ?string}> kind (url|sitemap), loc, lastmod */
    public static function parse(string $xml): \Generator
    {
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($xml === '') {
            return;
        }
        $reader = $xml[0] === '<' ? \XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT) : false;
        if (!$reader instanceof \XMLReader) {
            // plain-text sitemap: one URL per line
            foreach (preg_split('/\R/', $xml) ?: [] as $line) {
                if (preg_match('#^https?://\S+$#', trim($line))) {
                    yield ['url', trim($line), null];
                }
            }
            return;
        }
        $kind = null;
        $loc = null;
        $lastmod = null;
        while (@$reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                $name = $reader->localName;
                if ($name === 'url' || $name === 'sitemap') {
                    $kind = $name;
                    $loc = $lastmod = null;
                } elseif ($name === 'loc' && $kind !== null) {
                    $loc = trim($reader->readString());
                } elseif ($name === 'lastmod' && $kind !== null) {
                    $lastmod = trim($reader->readString());
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT && ($reader->localName === 'url' || $reader->localName === 'sitemap')) {
                if ($kind !== null && $loc !== null && $loc !== '') {
                    yield [$kind, $loc, $lastmod];
                }
                $kind = null;
            }
        }
        $reader->close();
    }

    /** Trim zero-width noise and resolve relative locations (crawl4ai _normalize_loc). */
    private static function cleanLoc(string $base, string $loc): ?string
    {
        $loc = trim(str_replace(["\u{200B}", "\u{FEFF}"], '', $loc));
        if ($loc === '') {
            return null;
        }
        return preg_match('#^https?://#i', $loc) ? $loc : Url::resolve($base, $loc);
    }
}
