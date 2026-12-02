<?php

declare(strict_types=1);

namespace Pam\Crawl\Pdf;

use Pam\Crawl\Pdf\Parser\Document;
use Pam\Crawl\Pdf\Parser\ImageWriter;
use Pam\Crawl\Pdf\Parser\LimitExceeded;
use Pam\Crawl\Pdf\Parser\PdfException;
use Pam\Crawl\Pdf\Parser\TextExtractor;

/**
 * PDF → text/Markdown/metadata/links/images (crawl4ai processors/pdf).
 *
 * Engines: 'poppler' (pdftotext/pdfinfo/pdfimages — fast and accurate when installed),
 * 'php' (built-in pure-PHP parser, no binaries: xref tables/streams, object streams,
 * incremental updates, repair, Flate/LZW/ASCII85/ASCIIHex/RunLength, fonts with encodings,
 * /Differences, Type0 + ToUnicode, RC4/AES encryption with an empty or given password) and
 * 'auto' (poppler when available, else php). Links always come from the PHP parser.
 * Limits: $maxBytes (file size), $maxPages, $timeout (seconds), $maxStreamBytes (per
 * decompressed stream — zip-bomb guard). Problems are reported by warnings(), never thrown.
 */
final class PdfDocument
{
    /** @var list<string>|null */
    private ?array $pages = null;
    /** @var array<string, string>|null */
    private ?array $info = null;
    private ?Document $doc = null;
    private bool $docFailed = false;
    /** @var list<string> */
    private array $warnings = [];
    private bool $truncated = false;
    private bool $ownsFile = false;

    /** @param string $engine 'auto' | 'poppler' | 'php' */
    public function __construct(
        public readonly string $path,
        private readonly float $timeout = 30.0,
        private readonly int $maxPages = 2000,
        private readonly string $engine = 'auto',
        private readonly int $maxBytes = 256 * 1024 * 1024,
        private readonly int $maxStreamBytes = 64 * 1024 * 1024,
        #[\SensitiveParameter] private readonly string $password = '',
    ) {
        if (!in_array($engine, ['auto', 'poppler', 'php'], true)) {
            throw new \InvalidArgumentException("engine must be 'auto', 'poppler' or 'php'");
        }
    }

    /** @param 'auto'|'poppler'|'php' $engine */
    public static function fromString(string $bytes, string $engine = 'auto', #[\SensitiveParameter] string $password = ''): self
    {
        $path = tempnam(sys_get_temp_dir(), 'pamcrawl-pdf-');
        file_put_contents($path, $bytes);
        $self = new self($path, engine: $engine, password: $password);
        $self->ownsFile = true;
        return $self;
    }

    public function __destruct()
    {
        if ($this->ownsFile && is_file($this->path)) {
            @unlink($this->path);
        }
    }

    /** Engine actually used for text: 'poppler' or 'php'. */
    public function engine(): string
    {
        return $this->engine === 'php' || ($this->engine === 'auto' && !self::has('pdftotext')) ? 'php' : 'poppler';
    }

    /** @return list<string> non-fatal problems (broken xref repaired, limits hit, unsupported features...) */
    public function warnings(): array
    {
        return array_values(array_unique([...$this->warnings, ...($this->doc->warnings ?? [])]));
    }

    /** True when a page, time or size limit cut the extraction short. */
    public function truncated(): bool
    {
        return $this->truncated;
    }

    /** @return list<string> text per page */
    public function pages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        if ($this->engine() === 'poppler') {
            $text = self::run(['pdftotext', '-enc', 'UTF-8', '-l', (string) $this->maxPages, '-layout', $this->path, '-'], $this->timeout);
            if ($text !== null) {
                $pages = explode("\f", $text);
                if (end($pages) === '') {
                    array_pop($pages);
                }
                return $this->pages = array_map(static fn (string $p): string => rtrim(preg_replace('/[ \t]+$/m', '', $p) ?? $p), $pages);
            }
            if ($this->engine === 'poppler') {
                $this->warnings[] = 'pdftotext failed';
                return $this->pages = [];
            }
        }
        $pages = [];
        foreach ($this->lazyPages() as $text) {
            $pages[] = $text;
        }
        return $this->pages = $pages;
    }

    /**
     * Streams page texts one at a time (pure-PHP engine; memory stays flat on big files).
     * @return \Generator<int, string> 1-based page number => text
     */
    public function lazyPages(): \Generator
    {
        if ($this->pages !== null) {
            foreach ($this->pages as $i => $p) {
                yield $i + 1 => $p;
            }
            return;
        }
        $doc = $this->doc();
        if ($doc === null) {
            return;
        }
        $extractor = new TextExtractor($doc);
        try {
            $all = $doc->pages();
            if (count($all) > $this->maxPages) {
                $this->truncated = true;
                $this->warnings[] = 'page limit: ' . $this->maxPages . ' of ' . count($all) . ' pages';
            }
            foreach (array_slice($all, 0, $this->maxPages) as $i => $page) {
                yield $i + 1 => self::clean($extractor->page($page));
            }
        } catch (LimitExceeded $e) {
            $this->truncated = true;
            $this->warnings[] = $e->getMessage();
        } catch (PdfException $e) {
            $this->warnings[] = $e->getMessage();
        }
    }

    /**
     * crawl4ai-style batch processing: pages in groups of $size (PHP has no threads; batches
     * bound memory and let callers flush/persist incrementally).
     * @return \Generator<int, array<int, string>> batch index => [page number => text]
     */
    public function batches(int $size = 4): \Generator
    {
        $batch = [];
        $n = 0;
        foreach ($this->lazyPages() as $no => $text) {
            $batch[$no] = $text;
            if (count($batch) >= max(1, $size)) {
                yield $n++ => $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $n => $batch;
        }
    }

    public function text(): string
    {
        return implode("\n\n", $this->pages());
    }

    public function markdown(): string
    {
        $info = $this->info();
        $out = [];
        if (($info['title'] ?? '') !== '') {
            $out[] = '# ' . $info['title'];
        }
        foreach ($this->pages() as $i => $page) {
            $page = self::paragraphs($page);
            if ($page !== '') {
                $out[] = '## Page ' . ($i + 1) . "\n\n" . $page;
            }
        }
        $links = $this->links();
        if ($links !== []) {
            $out[] = "## Links\n\n" . implode("\n", array_map(static fn ($l) => '- <' . $l . '>', $links));
        }
        return implode("\n\n", $out) . "\n";
    }

    /** @return array<string, string> title, author, subject, keywords, creator, producer, created, modified (ISO 8601), pages, encrypted, pdf_version, page_size, file_size */
    public function info(): array
    {
        if ($this->info !== null) {
            return $this->info;
        }
        $info = [];
        if ($this->engine() === 'poppler' && self::has('pdfinfo') && ($out = self::run(['pdfinfo', '-isodates', '-enc', 'UTF-8', $this->path], 10.0)) !== null) {
            foreach (preg_split('/\R/', $out) ?: [] as $line) {
                if (preg_match('/^([^:]+):\s*(.*)$/', $line, $m)) {
                    $key = match (strtolower(trim($m[1]))) {
                        'creationdate' => 'created', 'moddate' => 'modified', default => strtolower(str_replace(' ', '_', trim($m[1]))),
                    };
                    $info[$key] = trim($m[2]);
                }
            }
            foreach (['created', 'modified'] as $k) {
                if (isset($info[$k]) && ($iso = Document::date($info[$k])) !== null && str_starts_with($info[$k], 'D:')) {
                    $info[$k] = $iso;
                }
            }
        } elseif (($doc = $this->doc()) !== null) {
            try {
                $info = $doc->metadata();
                $pages = $doc->pages();
                $info['pages'] = (string) count($pages);
                $info['encrypted'] = $doc->encrypted ? 'yes (' . $doc->encryption . ')' : 'no';
                $version = $doc->catalog()?->name('Version');
                $info['pdf_version'] = $version !== null && $version > $doc->version ? $version : $doc->version;
                if ($pages !== []) {
                    $info['page_size'] = round($pages[0]->width(), 2) . ' x ' . round($pages[0]->height(), 2) . ' pts';
                }
                $info['file_size'] = strlen($doc->data) . ' bytes';
            } catch (PdfException $e) {
                $this->warnings[] = $e->getMessage();
            }
        } else {
            $info['encrypted'] = str_contains(implode(' ', $this->warnings), 'encrypted') ? 'yes' : 'no';
        }
        return $this->info = $info;
    }

    /** @return list<string> URI link annotations (internal /Dest links are ignored) */
    public function links(): array
    {
        $doc = $this->doc();
        if ($doc === null) {
            return [];
        }
        $found = [];
        try {
            foreach (array_slice($doc->pages(), 0, $this->maxPages) as $page) {
                foreach ($doc->links($page) as $uri) {
                    $found[$uri] = true;
                }
            }
        } catch (PdfException $e) {
            $this->warnings[] = $e->getMessage();
        }
        return array_keys($found);
    }

    /**
     * Extract embedded images as files (pdfimages with the poppler engine, else the PHP parser:
     * JPEG/JPEG 2000 as-is, raw samples as PNG, CCITT as TIFF).
     * @return list<string> file paths
     */
    public function images(string $directory, int $firstPage = 1, int $lastPage = 50): array
    {
        if ($this->engine() === 'poppler' && self::has('pdfimages')) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o775, true);
            }
            $prefix = rtrim($directory, '/') . '/img';
            self::run(['pdfimages', '-f', (string) $firstPage, '-l', (string) $lastPage, '-png', '-j', $this->path, $prefix], 60.0);
            return glob($prefix . '-*') ?: [];
        }
        $paths = [];
        foreach ($this->imageInfo($directory, $firstPage, $lastPage) as $img) {
            if (isset($img['path'])) {
                $paths[] = $img['path'];
            }
        }
        return $paths;
    }

    /**
     * Enumerate embedded images (pure-PHP), optionally saving them (crawl4ai _extract_images).
     * dpi is the effective resolution where the image is painted on the page (0 if unknown);
     * $quality > 0 re-encodes raw images as JPEG with GD instead of PNG.
     * @return list<array{page: int, name: string, width: int, height: int, bits_per_component: int, color_space: string, filter: string, dpi: int, format?: string, path?: string}>
     */
    public function imageInfo(?string $directory = null, int $firstPage = 1, int $lastPage = 50, int $quality = 0): array
    {
        $doc = $this->doc();
        if ($doc === null) {
            return [];
        }
        if ($directory !== null && !is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        $out = [];
        $seen = [];
        try {
            $pages = $doc->pages();
            $placer = new TextExtractor($doc, false);
            for ($p = max(1, $firstPage); $p <= min($lastPage, count($pages), $this->maxPages); $p++) {
                $page = $pages[$p - 1];
                $images = $doc->images($page);
                if ($images === []) {
                    continue;
                }
                $placer->page($page);
                $n = 0;
                foreach ($images as $key => $stream) {
                    $num = $stream->num;
                    $info = ImageWriter::info($doc, $stream);
                    $placed = $placer->placements[$num] ?? null;
                    $dpi = $placed !== null && $placed[0] > 0 && $placed[1] > 0
                        ? (int) round(min($info['width'] / ($placed[0] / 72), $info['height'] / ($placed[1] / 72))) : 0;
                    $entry = ['page' => $p, 'name' => (string) substr((string) $key, (int) strpos((string) $key, ':') + 1)] + $info + ['dpi' => $dpi];
                    $n++;
                    if ($directory !== null && !isset($seen[$num])) {
                        $seen[$num] = true;
                        try {
                            $encoded = ImageWriter::encode($doc, $stream, $quality);
                        } catch (LimitExceeded $e) {
                            if ($e->kind === 'seconds') {
                                throw $e;
                            }
                            $this->warnings[] = 'image ' . $num . ': ' . $e->getMessage();
                            $encoded = null;
                        } catch (PdfException $e) {
                            $this->warnings[] = 'image ' . $num . ': ' . $e->getMessage();
                            $encoded = null;
                        }
                        if ($encoded !== null) {
                            $file = rtrim($directory, '/') . sprintf('/page_%d_img_%d.%s', $p, $n, $encoded[0]);
                            file_put_contents($file, $encoded[1]);
                            $entry['format'] = $encoded[0];
                            $entry['path'] = $file;
                        }
                    }
                    $out[] = $entry;
                }
            }
        } catch (LimitExceeded $e) {
            $this->truncated = true;
            $this->warnings[] = $e->getMessage();
        } catch (PdfException $e) {
            $this->warnings[] = $e->getMessage();
        }
        return $out;
    }

    /** The pure-PHP document (null when unreadable — see warnings()). */
    public function document(): ?Document
    {
        return $this->doc();
    }

    private function doc(): ?Document
    {
        if ($this->doc !== null || $this->docFailed) {
            return $this->doc;
        }
        try {
            return $this->doc = Document::open($this->path, $this->maxBytes, $this->maxStreamBytes, $this->timeout, $this->password);
        } catch (LimitExceeded $e) {
            $this->truncated = true;
            $this->warnings[] = $e->getMessage();
        } catch (PdfException $e) {
            $this->warnings[] = $e->getMessage();
        }
        $this->docFailed = true;
        return null;
    }

    private static function clean(string $text): string
    {
        $text = preg_replace('/[ \t]+$/m', '', $text) ?? $text;
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    private static function paragraphs(string $page): string
    {
        // join hard-wrapped lines inside paragraphs, keep blank-line breaks
        $page = preg_replace('/(?<=[^\n.:;!?])\n(?=[a-z(])/u', ' ', $page) ?? $page;
        $page = preg_replace('/[ \t]{2,}/', ' ', $page) ?? $page;
        $page = preg_replace('/\n{3,}/', "\n\n", $page) ?? $page;
        return trim($page);
    }

    private static function has(string $binary): bool
    {
        static $cache = [];
        return $cache[$binary] ??= (function () use ($binary): bool {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
                if ($dir !== '' && is_executable($dir . '/' . $binary)) {
                    return true;
                }
            }
            return false;
        })();
    }

    /** @param list<string> $command */
    private static function run(array $command, float $timeout): ?string
    {
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $w = $e = null;
            if (@stream_select($read, $w, $e, 0, 200_000) > 0) {
                foreach ($read as $r) {
                    $chunk = (string) fread($r, 65536);
                    if ($r === $pipes[1]) {
                        $out .= $chunk;
                    }
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) > $deadline || strlen($out) > 200_000_000) {
                proc_terminate($proc); // our own child only
                break;
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return $status['exitcode'] === 0 || $code === 0 ? $out : ($out !== '' ? $out : null);
    }
}
