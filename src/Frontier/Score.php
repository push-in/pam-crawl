<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

/**
 * crawl4ai URL scorers, as small composable closures:
 *   Score::keywords('queue', 'jobs')->weight(2) , Score::all(Score::depth(3), Score::freshness())
 */
final class Score implements Scorer
{
    /** @param \Closure(Candidate): float $fn */
    private function __construct(private readonly \Closure $fn, private readonly float $weight = 1.0)
    {
    }

    public function score(Candidate $c): float
    {
        return ($this->fn)($c) * $this->weight;
    }

    public function weight(float $weight): self
    {
        return new self($this->fn, $weight);
    }

    /** Share of keywords present in the URL or anchor text (crawl4ai KeywordRelevanceScorer, plus anchor text). */
    public static function keywords(string ...$keywords): self
    {
        $keywords = array_values(array_filter(array_map('mb_strtolower', $keywords)));
        return new self(static function (Candidate $c) use ($keywords): float {
            if ($keywords === []) {
                return 0.0;
            }
            $haystack = mb_strtolower(rawurldecode($c->url) . ' ' . $c->anchor . ' ' . $c->context);
            $hits = 0;
            foreach ($keywords as $k) {
                $hits += str_contains($haystack, $k) ? 1 : 0;
            }
            return $hits / count($keywords);
        });
    }

    /** crawl4ai PathDepthScorer: closer to the optimal path depth scores higher. */
    public static function depth(int $optimal = 3): self
    {
        return new self(static function (Candidate $c) use ($optimal): float {
            $path = trim((string) parse_url($c->url, PHP_URL_PATH), '/');
            $depth = $path === '' ? 0 : substr_count($path, '/') + 1;
            $d = abs($depth - $optimal);
            return [1.0, 0.5, 0.333, 0.25][$d] ?? 1 / (1 + $d);
        });
    }

    /** crawl4ai FreshnessScorer: newest year in the URL. */
    public static function freshness(?int $currentYear = null): self
    {
        $currentYear ??= (int) date('Y');
        return new self(static function (Candidate $c) use ($currentYear): float {
            if (!preg_match_all('#(?:^|[/_-])((?:19|20)\d{2})(?=$|[/_.-])#', $c->url, $m)) {
                return 0.5;
            }
            $diff = $currentYear - max(array_map('intval', $m[1]));
            return $diff < 0 ? 1.0 : ([1.0, 0.9, 0.8, 0.7, 0.6, 0.5][$diff] ?? max(0.1, 1 - 0.1 * $diff));
        });
    }

    /** @param array<string, float> $weights extension (".pdf") or regex => weight */
    public static function contentType(array $weights): self
    {
        return new self(static function (Candidate $c) use ($weights): float {
            $path = strtolower((string) parse_url($c->url, PHP_URL_PATH));
            foreach ($weights as $pattern => $weight) {
                if ((str_starts_with($pattern, '.') && str_ends_with($path, $pattern)) || (!str_starts_with($pattern, '.') && @preg_match('#' . $pattern . '#i', $path))) {
                    return $weight;
                }
            }
            return 0.0;
        });
    }

    /** @param array<string, float> $weights domain => weight */
    public static function domains(array $weights, float $default = 0.5): self
    {
        return new self(static function (Candidate $c) use ($weights, $default): float {
            $host = strtolower((string) parse_url($c->url, PHP_URL_HOST));
            foreach ($weights as $domain => $weight) {
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    return $weight;
                }
            }
            return $default;
        });
    }

    /** crawl4ai calculate_link_intrinsic_score (0..10) adapted to URL + anchor text. */
    public static function intrinsic(): self
    {
        return new self(static function (Candidate $c): float {
            $url = strtolower($c->url);
            $text = strtolower(trim($c->anchor));
            $s = 0.0;
            if (preg_match('#/(docs|api|guide|tutorial|reference|manual)/#', $url)) {
                $s += 2;
            } elseif (preg_match('#/(blog|article|post|news)/#', $url)) {
                $s += 1;
            }
            if (preg_match('#/(admin|login|cart|checkout|track|click)/#', $url)) {
                $s -= 1.5;
            }
            $depth = substr_count($url, '/') - 2;
            $s += $depth <= 2 ? 1 : ($depth > 5 ? -0.5 : 0);
            $s += str_starts_with($url, 'https') ? 0.5 : 0;
            if (strlen($text) > 3) {
                $s += 1;
                $words = str_word_count($text);
                $s += $words >= 2 ? 0.5 : 0;
                $s += $words >= 4 ? 0.5 : 0;
            }
            if (in_array($text, ['click here', 'read more', 'more info', 'link', 'here', 'saiba mais', 'leia mais', 'clique aqui'], true)) {
                $s -= 1;
            }
            return max(0.0, min(10.0, $s)) / 10;
        });
    }

    /** crawl4ai CompositeScorer (normalized average). */
    public static function all(Scorer ...$scorers): self
    {
        return new self(static function (Candidate $c) use ($scorers): float {
            if ($scorers === []) {
                return 0.0;
            }
            $sum = 0.0;
            foreach ($scorers as $s) {
                $sum += $s->score($c);
            }
            return $sum / count($scorers);
        });
    }

    /** @param callable(Candidate): float $fn */
    public static function using(callable $fn): self
    {
        return new self(\Closure::fromCallable($fn));
    }
}
