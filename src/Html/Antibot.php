<?php

declare(strict_types=1);

namespace Pam\Crawl\Html;

use Pam\Crawl\Fetch\Response;

/**
 * Recognizes bot-challenge / block pages (crawl4ai antibot_detector tiers), so
 * they are reported as failures — and can be retried through another proxy or
 * a fallback fetcher — instead of being indexed as content.
 */
final class Antibot
{
    /** Tier 1: vendor fingerprints that are conclusive on their own. */
    private const array TIER1 = [
        'akamai' => ['/Reference\s*&?#?\s*#?\s*[\d.]+[a-f\d.]+/i', '/Pardon Our Interruption/i'],
        'cloudflare' => ['/__cf_chl_f_tk|cf_chl_opt|cf-error-code|\/cdn-cgi\/challenge-platform\/[^"\']*orchestrate|<title>Attention Required! \| Cloudflare/i'],
        'perimeterx' => ['/_pxAppId|captcha\.px-cdn\.net|px-captcha/i'],
        'datadome' => ['/captcha-delivery\.com|geo\.captcha-delivery/i'],
        'imperva' => ['/_Incapsula_Resource|Incapsula incident ID/i'],
        'sucuri' => ['/sucuri_cloudproxy|Sucuri WebSite Firewall - Access Denied/i'],
        'kasada' => ['/KPSDK\.|kpsdk-load/i'],
        'aws waf' => ['/aws-waf-token|awswaf\.com\/.*challenge/i'],
        'network policy' => ['/blocked by network security|You have been blocked/i'],
    ];
    /** Tier 2: generic phrases, only trusted on small error pages. */
    private const string TIER2 = '/Access Denied|Checking your browser|<title>\s*Just a moment|g-recaptcha|h-captcha|hcaptcha\.com\/1\/api|Access to This Page Has Been Blocked|blocked by security|Request unsuccessful|Please verify you are a human|unusual traffic from your computer/i';

    public static function detect(Response $response): ?string
    {
        $status = $response->status;
        if ($status === 429) {
            return 'rate limited (HTTP 429)';
        }
        $body = $response->body;
        $head = substr($body, 0, 15_000);
        foreach (self::TIER1 as $vendor => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $head)) {
                    // vendor scripts also load on normal pages: require a thin page or an error status
                    if ($status >= 400 || self::visibleText($body) < 1500) {
                        return 'blocked by ' . $vendor;
                    }
                }
            }
        }
        $isData = (bool) preg_match('#json|xml#', $response->contentType());
        if (($status === 403 || $status === 503) && !$isData) {
            return preg_match(self::TIER2, $head, $m) ? 'blocked (HTTP ' . $status . ': ' . strtolower($m[0]) . ')' : 'blocked (HTTP ' . $status . ')';
        }
        if ($status >= 400 && strlen($body) < 10_000 && preg_match(self::TIER2, $head, $m)) {
            return 'blocked (' . strtolower(strip_tags($m[0])) . ')';
        }
        if ($status === 200 && strlen($body) < 60_000 && self::visibleText($body) < 300 && preg_match(self::TIER2, $head, $m)) {
            return 'challenge page (' . strtolower(strip_tags($m[0])) . ')';
        }
        return null;
    }

    /**
     * A client-rendered app shell: almost no visible text, an empty mount point,
     * script-heavy. Content may still be available via `$page->embedded` (tier 1).
     */
    public static function isShell(Response $response): bool
    {
        $body = $response->body;
        if (strlen($body) > 400_000 || !$response->isHtml()) {
            return false;
        }
        $text = self::visibleText($body);
        if ($text > 1500) {
            return false;
        }
        // content shipped as data and painted by an inline script (e.g. `var data = [...]; document.write(...)`)
        $inline = 0;
        $builds = false;
        if (preg_match_all('#<script(?![^>]*\bsrc=)(?![^>]*type=["\'](?:application/(?:ld\+)?json|text/template))[^>]*>(.*?)</script>#is', $body, $scripts)) {
            foreach ($scripts[1] as $code) {
                $inline += strlen($code);
                $builds = $builds || (bool) preg_match('#document\.write|\.innerHTML\s*[+]?=|insertAdjacentHTML|appendChild\(|createRoot\(|hydrateRoot\(|ReactDOM\.render|createApp\(|new Vue\(|\.mount\(|\$\(\s*["\'][^"\']+["\']\s*\)\.(html|append)\(#', $code);
            }
        }
        if ($builds && $inline > max(2000, 3 * $text)) {
            return true;
        }
        if ($text > 200) {
            return false;
        }
        $signals = 0;
        $signals += preg_match('#<div[^>]+id=["\'](root|app|__next|__nuxt|svelte|main-app|q-app)["\'][^>]*>\s*</div>#i', $body) ? 1 : 0;
        $signals += substr_count(strtolower($body), '<script') >= 3 ? 1 : 0;
        $signals += preg_match('#<noscript>[^<]*(enable javascript|javascript (is )?required|ative o javascript)#i', $body) ? 1 : 0;
        $signals += !preg_match('#<(p|h[1-6]|article|section|li|td|pre)[\s>]#i', preg_replace('#<(script|noscript|style)[^>]*>.*?</\1>#is', '', $body) ?? '') ? 1 : 0;
        return $signals >= 2;
    }

    private static function visibleText(string $html): int
    {
        $html = substr($html, 0, 500_000);
        $text = preg_replace('#<(script|style|noscript|template|svg)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        return mb_strlen(trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($text))) ?? ''));
    }
}
