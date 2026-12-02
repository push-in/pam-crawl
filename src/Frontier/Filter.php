<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

/** crawl4ai URL filters (URLPatternFilter, DomainFilter, ContentTypeFilter) as composable predicates. */
final class Filter implements UrlFilter
{
    private const array EXTENSIONS = [
        'html' => ['', 'html', 'htm', 'xhtml', 'php', 'asp', 'aspx', 'jsp', 'shtml', 'cfm'],
        'pdf' => ['pdf'], 'json' => ['json'], 'xml' => ['xml', 'rss', 'atom'], 'text' => ['txt', 'md', 'csv'],
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico'],
    ];
    private const array ASSETS = ['css', 'js', 'mjs', 'map', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'jpg', 'jpeg', 'png', 'gif',
        'webp', 'avif', 'svg', 'ico', 'bmp', 'mp4', 'webm', 'mp3', 'wav', 'ogg', 'avi', 'mov', 'zip', 'gz', 'tgz', 'rar', '7z',
        'exe', 'dmg', 'apk', 'iso', 'bin', 'msi', 'deb', 'rpm'];

    /** @param \Closure(Candidate): bool $fn */
    private function __construct(private readonly \Closure $fn)
    {
    }

    public function accepts(Candidate $c): bool
    {
        return ($this->fn)($c);
    }

    public function not(): self
    {
        $fn = $this->fn;
        return new self(static fn (Candidate $c): bool => !$fn($c));
    }

    /**
     * crawl4ai URLPatternFilter semantics: "/docs/*" path prefix, "*.pdf" extension,
     * "^regex$", or a glob ("**" any depth, "{a,b}" alternation) over the full URL.
     */
    public static function patterns(string ...$patterns): self
    {
        $compiled = array_map(self::compile(...), $patterns);
        return new self(static function (Candidate $c) use ($compiled): bool {
            foreach ($compiled as $test) {
                if ($test($c->url)) {
                    return true;
                }
            }
            return false;
        });
    }

    /**
     * @param list<string> $allowed
     * @param list<string> $blocked
     */
    public static function domains(array $allowed = [], array $blocked = []): self
    {
        $norm = static fn (array $l): array => array_map(static fn ($d) => strtolower(ltrim($d, '.')), $l);
        $allowed = $norm($allowed);
        $blocked = $norm($blocked);
        $in = static function (string $host, array $list): bool {
            foreach ($list as $d) {
                if ($host === $d || str_ends_with($host, '.' . $d)) {
                    return true;
                }
            }
            return false;
        };
        return new self(static function (Candidate $c) use ($allowed, $blocked, $in): bool {
            $host = strtolower((string) parse_url($c->url, PHP_URL_HOST));
            if ($in($host, $blocked)) {
                return false;
            }
            return $allowed === [] || $in($host, $allowed);
        });
    }

    /** Allowed content kinds by URL extension (html, pdf, json, xml, text, image); extension-less URLs pass. */
    public static function types(string ...$kinds): self
    {
        $exts = [];
        foreach ($kinds as $kind) {
            foreach (self::EXTENSIONS[$kind] ?? [ltrim($kind, '.')] as $e) {
                $exts[$e] = true;
            }
        }
        return new self(static fn (Candidate $c): bool => isset($exts[self::extension($c->url)]));
    }

    /** Skip static assets and binaries (on by default for deep crawls). */
    public static function noAssets(): self
    {
        $assets = array_fill_keys(self::ASSETS, true);
        return new self(static fn (Candidate $c): bool => !isset($assets[self::extension($c->url)]));
    }

    /** crawl4ai _is_nonsense_url: admin/login/cart/search/print/feeds/robots and friends. */
    public static function noNonsense(): self
    {
        return new self(static function (Candidate $c): bool {
            $path = strtolower((string) parse_url($c->url, PHP_URL_PATH));
            if (preg_match('#/(wp-admin|wp-login|admin|login|signin|sign-in|signup|sign-up|register|logout|checkout|cart|account|profile|search|404|error|cgi-bin|scripts|includes|print|share|feed|rss|xmlrpc)(/|\.|$)#', $path)) {
                return false;
            }
            if (preg_match('#/(robots\.txt|sitemap[^/]*\.xml|ads\.txt|humans\.txt|security\.txt|manifest\.json|favicon[^/]*)$#', $path)) {
                return false;
            }
            if (preg_match('#/\.#', $path)) {
                return false;
            }
            $query = strtolower((string) parse_url($c->url, PHP_URL_QUERY));
            return !preg_match('/(^|&)(replytocom|share|print|format=amp|action=edit|action=history|oldid|diff)=?/', $query);
        });
    }

    /** @param callable(Candidate): bool $fn */
    public static function using(callable $fn): self
    {
        return new self(\Closure::fromCallable($fn));
    }

    private static function extension(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $last = substr($path, (int) strrpos($path, '/') + 1);
        $dot = strrpos($last, '.');
        return $dot === false ? '' : strtolower(substr($last, $dot + 1));
    }

    /** @return \Closure(string): bool */
    private static function compile(string $pattern): \Closure
    {
        if (str_starts_with($pattern, '^') || str_ends_with($pattern, '$') || str_contains($pattern, '\d')) {
            $regex = '#' . str_replace('#', '\#', $pattern) . '#';
            return static fn (string $url): bool => (bool) preg_match($regex, $url);
        }
        if (str_starts_with($pattern, '*.') && !str_contains($pattern, '/')) {
            $ext = strtolower(substr($pattern, 2));
            return static fn (string $url): bool => self::extension($url) === $ext;
        }
        if (str_starts_with($pattern, '/')) {
            $prefix = rtrim($pattern, '*');
            $isPrefix = str_ends_with($pattern, '*') && !str_contains(rtrim($pattern, '*'), '*');
            $glob = self::globRegex($pattern);
            return static function (string $url) use ($prefix, $isPrefix, $glob): bool {
                $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
                return $isPrefix ? str_starts_with($path, $prefix) : (bool) preg_match('#^' . $glob . '$#', $path);
            };
        }
        $glob = self::globRegex($pattern);
        return static fn (string $url): bool => (bool) preg_match('#' . $glob . '#', $url);
    }

    private static function globRegex(string $glob): string
    {
        $out = '';
        $len = strlen($glob);
        for ($i = 0; $i < $len; ++$i) {
            $c = $glob[$i];
            if ($c === '*') {
                if (($glob[$i + 1] ?? '') === '*') {
                    $out .= '.*';
                    ++$i;
                } else {
                    $out .= '[^/]*';
                }
            } elseif ($c === '?') {
                $out .= '.';
            } elseif ($c === '{') {
                $end = strpos($glob, '}', $i);
                if ($end === false) {
                    $out .= '\{';
                    continue;
                }
                $out .= '(' . implode('|', array_map(static fn ($p) => preg_quote($p, '#'), explode(',', substr($glob, $i + 1, $end - $i - 1)))) . ')';
                $i = $end;
            } else {
                $out .= preg_quote($c, '#');
            }
        }
        return $out;
    }
}
