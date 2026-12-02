<?php

declare(strict_types=1);

namespace Pam\Crawl\Render;

/**
 * Browser-side options (crawl4ai CrawlerRunConfig/BrowserConfig browser fields).
 * Ignored by plain HTTP fetching; honoured by a Renderer.
 */
final readonly class RenderOptions
{
    /**
     * @param list<string> $js scripts run after load (crawl4ai js_code)
     * @param list<string> $jsBeforeWait scripts run before waiting (js_code_before_wait)
     * @param list<string> $initScripts scripts added before any page script (init_scripts)
     * @param list<string> $blockResources resource types to block: image, media, font, stylesheet, script, xhr, other
     * @param array{int, int} $viewport
     * @param array{latitude: float, longitude: float, accuracy?: float}|null $geolocation
     * @param array<string, mixed> $extra implementation-specific settings
     */
    public function __construct(
        public array $js = [],
        public array $jsBeforeWait = [],
        public array $initScripts = [],
        /** "css:selector", "js:() => bool expression", or a bare CSS selector */
        public ?string $waitFor = null,
        public float $waitForTimeout = 30.0,
        /** 'domcontentloaded' | 'load' | 'networkidle' */
        public string $waitUntil = 'domcontentloaded',
        public float $pageTimeout = 60.0,
        public float $delayBeforeReturn = 0.1,
        public bool $waitForImages = false,
        public bool $scanFullPage = false,
        public float $scrollDelay = 0.2,
        public ?int $maxScrollSteps = null,
        public ?VirtualScroll $virtualScroll = null,
        public bool $screenshot = false,
        public bool $fullPageScreenshot = true,
        public bool $pdf = false,
        public bool $mhtml = false,
        public bool $captureNetwork = false,
        public bool $captureConsole = false,
        public bool $processIframes = false,
        public bool $flattenShadowDom = false,
        public bool $removeOverlays = false,
        public bool $removeConsentPopups = false,
        public bool $simulateUser = false,
        public bool $stealth = false,
        public array $blockResources = [],
        public array $viewport = [1280, 800],
        public float $deviceScaleFactor = 1.0,
        public bool $mobile = false,
        public ?string $locale = null,
        public ?string $timezone = null,
        public ?array $geolocation = null,
        public ?string $userDataDir = null,
        /** keep the tab alive across calls with the same id (crawl4ai session_id) */
        public ?string $sessionId = null,
        /** 'chrome' | 'lightpanda' | a CDP websocket URL */
        public string $engine = 'auto',
        public bool $headless = true,
        public array $extra = [],
    ) {
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::build(self::class, array_merge(get_object_vars($this), $changes));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $args
     * @return T
     */
    private static function build(string $class, array $args): object
    {
        return new $class(...$args);
    }

    /** Whether any option needs a real browser regardless of the page. */
    public function requiresBrowser(): bool
    {
        return $this->js !== [] || $this->jsBeforeWait !== [] || $this->waitFor !== null || $this->scanFullPage
            || $this->virtualScroll !== null || $this->screenshot || $this->pdf || $this->mhtml || $this->captureNetwork
            || $this->captureConsole || $this->simulateUser || $this->sessionId !== null;
    }
}
