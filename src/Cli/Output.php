<?php

declare(strict_types=1);

namespace Pam\Crawl\Cli;

use Pam\Crawl\Page;

/** Data goes to stdout (or -O file); progress, warnings and errors go to stderr. */
final class Output
{
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;
    private readonly bool $color;
    private bool $owned = false;

    /**
     * @param resource|null $out
     * @param resource|null $err
     */
    public function __construct($out = null, $err = null, public readonly bool $verbose = false)
    {
        $this->out = $out ?? STDOUT;
        $this->err = $err ?? STDERR;
        $this->color = getenv('NO_COLOR') === false && function_exists('posix_isatty') && @posix_isatty($this->err);
    }

    public static function toFile(string $path, bool $verbose): self
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory {$dir}");
        }
        $fh = @fopen($path, 'wb');
        if ($fh === false) {
            throw new \RuntimeException("Cannot write {$path}");
        }
        $self = new self($fh, STDERR, $verbose);
        $self->owned = true;
        return $self;
    }

    public function write(string $data): void
    {
        fwrite($this->out, $data);
    }

    public function line(string $data = ''): void
    {
        fwrite($this->out, $data . "\n");
    }

    public function error(string $message): void
    {
        fwrite($this->err, $this->paint('31', 'error') . ': ' . $message . "\n");
    }

    public function warn(string $message): void
    {
        fwrite($this->err, $this->paint('33', 'warning') . ': ' . $message . "\n");
    }

    public function info(string $message): void
    {
        if ($this->verbose) {
            fwrite($this->err, $this->paint('2', $message) . "\n");
        }
    }

    public function page(Page $page): void
    {
        if (!$this->verbose) {
            return;
        }
        $status = $page->ok ? $this->paint('32', (string) $page->status) : $this->paint('31', $page->status > 0 ? (string) $page->status : 'ERR');
        $extra = $page->ok ? '' : '  ' . $this->paint('31', (string) $page->error);
        fwrite($this->err, sprintf("%s %6.2fs %9s %s%s%s%s\n",
            $status,
            $page->elapsed,
            self::bytes(strlen($page->html)),
            $page->depth > 0 ? str_repeat('  ', min($page->depth, 6)) : '',
            $page->url,
            $page->fromCache ? $this->paint('36', ' (cache)') : '',
            $extra,
        ));
    }

    public function summary(int $pages, int $failed, int $bytes, float $seconds): void
    {
        if ($this->verbose) {
            fwrite($this->err, $this->paint('1', sprintf('%d page%s, %d failed, %s in %.2fs', $pages, $pages === 1 ? '' : 's', $failed, self::bytes($bytes), $seconds)) . "\n");
        }
    }

    public function close(): void
    {
        if ($this->owned) {
            fclose($this->out);
            $this->owned = false;
        }
    }

    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => sprintf('%.1f MB', $bytes / 1048576),
            $bytes >= 1024 => sprintf('%.1f KB', $bytes / 1024),
            default => $bytes . ' B',
        };
    }

    private function paint(string $code, string $text): string
    {
        return $this->color ? "\033[{$code}m{$text}\033[0m" : $text;
    }
}
