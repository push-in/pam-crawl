<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/** Line-by-line writer for a SeedCache list; atomic rename on commit, discarded otherwise. */
final class CacheWriter
{
    /** @var resource|null */
    private $fp = null;
    private string $tmp = '';

    public function __construct(private readonly ?string $path)
    {
        if ($path !== null) {
            $this->tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $fp = @fopen($this->tmp, 'wb');
            $this->fp = $fp === false ? null : $fp;
        }
    }

    public function write(string $line): void
    {
        if ($this->fp !== null && @fwrite($this->fp, str_replace(["\r", "\n"], '', $line) . "\n") === false) {
            $this->abort();
        }
    }

    public function commit(): void
    {
        if ($this->fp === null || $this->path === null) {
            return;
        }
        fclose($this->fp);
        $this->fp = null;
        if (!@rename($this->tmp, $this->path)) {
            @unlink($this->tmp);
        }
    }

    public function abort(): void
    {
        if ($this->fp !== null) {
            fclose($this->fp);
            $this->fp = null;
            @unlink($this->tmp);
        }
    }

    public function __destruct()
    {
        $this->abort();
    }
}
