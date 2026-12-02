<?php

declare(strict_types=1);

namespace Pam\Crawl\Hub;

/**
 * crawl4ai CrawlerHub: a registry of named, ready-made crawlers.
 *
 *   $data = Hub::get('article')?->run('https://blog.example.com/post');
 *   Hub::register(MyShopCrawler::class);            // or just load a class with #[AsCrawler('shop')]
 *   foreach (Hub::all() as $name => $info) { echo $name, ': ', $info['description'], "\n"; }
 *
 * Discovery (first use, refreshed when new classes appear): the built-in crawlers in
 * src/Hub/Crawlers/, every loaded class implementing Hub\Crawler with #[AsCrawler], and
 * classes passed to register(). A class without the attribute is named after its short
 * class name minus a "Crawler" suffix, in snake_case.
 */
final class Hub
{
    /** @var array<string, class-string<Crawler>> */
    private static array $crawlers = [];
    private static bool $builtins = false;
    private static int $scanned = 0;

    /** A fresh instance of the named crawler, or null. */
    public static function get(string $name): ?Crawler
    {
        $class = self::find($name);
        return $class === null ? null : new $class();
    }

    /** @return class-string<Crawler>|null */
    public static function find(string $name): ?string
    {
        self::discover();
        return self::$crawlers[strtolower($name)] ?? null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function run(string $name, string $url, array $options = []): array
    {
        $crawler = self::get($name) ?? throw new \InvalidArgumentException("Unknown hub crawler \"$name\" (available: " . implode(', ', self::names()) . ')');
        return $crawler->run($url, $options);
    }

    /** Registers a crawler class under its #[AsCrawler] name, or under $name. */
    public static function register(string $class, ?string $name = null): string
    {
        if (!class_exists($class) || !is_subclass_of($class, Crawler::class)) {
            throw new \InvalidArgumentException("$class must be a class implementing " . Crawler::class);
        }
        $name = strtolower($name ?? self::nameOf($class));
        if ($name === '' || preg_match('/^[a-z0-9][a-z0-9_.-]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid hub crawler name \"$name\"");
        }
        self::$crawlers[$name] = $class;
        return $name;
    }

    /** @return list<string> */
    public static function names(): array
    {
        self::discover();
        $names = array_keys(self::$crawlers);
        sort($names);
        return $names;
    }

    /** @return array<string, array{class: class-string<Crawler>, description: string, version: string, meta: array<string, mixed>}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::names() as $name) {
            $class = self::$crawlers[$name];
            $info = self::attribute($class);
            $out[$name] = ['class' => $class, 'description' => $info->description ?? '', 'version' => $info->version ?? '', 'meta' => $info->meta ?? []];
        }
        return $out;
    }

    /** Forgets registrations (tests). */
    public static function reset(): void
    {
        self::$crawlers = [];
        self::$builtins = false;
        self::$scanned = 0;
    }

    private static function discover(): void
    {
        if (!self::$builtins) {
            self::$builtins = true;
            foreach (glob(__DIR__ . '/Crawlers/*.php') ?: [] as $file) {
                $class = __NAMESPACE__ . '\\Crawlers\\' . basename($file, '.php');
                if (class_exists($class) && is_subclass_of($class, Crawler::class)) {
                    self::$crawlers[strtolower(self::nameOf($class))] ??= $class;
                }
            }
        }
        $declared = get_declared_classes();
        if (count($declared) === self::$scanned) {
            return;
        }
        foreach (array_slice($declared, self::$scanned) as $class) {
            if (is_subclass_of($class, Crawler::class) && self::attribute($class) !== null && !(new \ReflectionClass($class))->isAbstract()) {
                self::$crawlers[strtolower(self::nameOf($class))] ??= $class;
            }
        }
        self::$scanned = count($declared);
    }

    /** @param class-string $class */
    private static function nameOf(string $class): string
    {
        $info = self::attribute($class);
        if ($info !== null) {
            return $info->name;
        }
        $short = substr(strrchr('\\' . $class, '\\') ?: $class, 1);
        $short = preg_replace('/Crawler$/', '', $short) ?: $short;
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
    }

    /** @param class-string $class */
    private static function attribute(string $class): ?AsCrawler
    {
        $attr = (new \ReflectionClass($class))->getAttributes(AsCrawler::class)[0] ?? null;
        return $attr?->newInstance();
    }
}
