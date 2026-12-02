<?php

declare(strict_types=1);

namespace Pam\Crawl\Seed;

/** @internal per-transfer sink for HeadFetcher: keeps headers of the last response and stops early. */
final class ProbeBuffer
{
    /** @var array<string, list<string>> */
    public array $headers = [];
    public string $body = '';
    public bool $stopped = false;
    private bool $headSeen = false;

    public function __construct(private readonly Probe $probe)
    {
    }

    public function header(\CurlHandle $handle, string $line): int
    {
        if (str_starts_with($line, 'HTTP/')) {
            $this->headers = [];
        } elseif (($colon = strpos($line, ':')) !== false) {
            $this->headers[strtolower(trim(substr($line, 0, $colon)))][] = trim(substr($line, $colon + 1));
        }
        return strlen($line);
    }

    public function write(\CurlHandle $handle, string $chunk): int
    {
        $before = strlen($this->body);
        $room = $this->probe->maxBytes - $before;
        $this->body .= $room < strlen($chunk) ? substr($chunk, 0, max(0, $room)) : $chunk;
        if ($this->probe->untilHead) {
            $at = stripos($this->body, '</head>', max(0, $before - 6));
            if ($at !== false) {
                $this->body = substr($this->body, 0, $at + 7);
                $this->headSeen = true;
                $this->stopped = true;
                return -1;
            }
        }
        if (strlen($this->body) >= $this->probe->maxBytes) {
            $this->stopped = true;
            return -1;
        }
        return strlen($chunk);
    }

    /** crawl4ai keeps at most 10 KB when the head never closed within the byte budget. */
    public function finalBody(): string
    {
        if ($this->probe->untilHead && !$this->headSeen && strlen($this->body) > 10_240) {
            return substr($this->body, 0, 10_240);
        }
        return $this->body;
    }
}
