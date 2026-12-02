<?php

declare(strict_types=1);

namespace Pam\Crawl\Render;

use Pam\Crawl\Fetch\Request;
use Pam\Crawl\Fetch\Response;

/**
 * A JavaScript-capable page renderer (implemented by pushinbr/pam-crawl-browser
 * over Chrome or Lightpanda, or by your own service). The core stays browserless:
 * a renderer is only used for pages that need it, or when browser-only features
 * (js, screenshots, PDF...) are requested.
 */
interface Renderer
{
    /**
     * Render the requests (the implementation decides how many tabs run at once)
     * and yield one Response per request, in completion order. Browser artifacts
     * (screenshot, pdf, mhtml, network, console, js results) go in Response::$artifacts.
     *
     * @param list<Request> $requests
     * @return iterable<Response>
     */
    public function render(array $requests, RenderOptions $options): iterable;

    /** Release browser processes/tabs. Must be idempotent. */
    public function close(): void;
}
