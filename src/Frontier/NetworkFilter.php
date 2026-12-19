<?php

declare(strict_types=1);

namespace Pam\Crawl\Frontier;

use Pam\Crawl\Options;

/**
 * A URL filter that fetches the candidates itself (SeoFilter, ContentRelevanceFilter peek at
 * their `<head>`). The crawler binds it to its own transport before the crawl starts, so those
 * requests carry the crawl's URL guard, curl options, proxies and user agent.
 */
interface NetworkFilter extends UrlFilter
{
    /** The filter bound to the crawl's transport; the same filter when it brought its own HeadCache. */
    public function forCrawl(Options $options): UrlFilter;
}
