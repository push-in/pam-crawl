<?php

declare(strict_types=1);

namespace Pam\Crawl\Fetch;

/**
 * Streams headers/body of one transfer. Text the crawler can parse stays in
 * memory (bounded by maxBytes); anything else is either skipped before its body
 * is downloaded, or — when a downloads directory is configured — streamed
 * straight to disk (crawl4ai downloaded_files) without touching RAM.
 */
final class Buffer
{
    /** @var array<string, list<string>> */
    public array $headers = [];
    public string $body = '';
    public ?string $abortReason = null;
    public ?string $file = null;
    /** @var resource|null */
    private $handle = null;
    private int $written = 0;
    private bool $decided = false;
    private int $status = 0;

    /** @param list<string> $acceptTypes substrings matched against Content-Type; empty accepts all */
    public function __construct(
        private readonly int $maxBytes,
        private readonly array $acceptTypes,
        private readonly ?string $downloadDir = null,
        private readonly int $maxDownloadBytes = 512 * 1024 * 1024,
        private readonly string $url = '',
        /** drop the body of a 3xx with Location (the Fetcher follows it itself, as curl does) */
        private readonly bool $skipRedirectBodies = false,
    ) {
    }

    public function header(\CurlHandle $handle, string $line): int
    {
        $length = strlen($line);
        if (str_starts_with($line, 'HTTP/')) {
            $this->headers = []; // new response after a redirect
            $this->status = (int) (explode(' ', $line, 3)[1] ?? 0);
            return $length;
        }
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $name = strtolower(trim(substr($line, 0, $colon)));
            $this->headers[$name][] = trim(substr($line, $colon + 1));
        }
        return $length;
    }

    public function write(\CurlHandle $handle, string $chunk): int
    {
        if ($this->skipRedirectBodies && Fetcher::isRedirect($this->status) && isset($this->headers['location'])) {
            return strlen($chunk);
        }
        if (!$this->decided) {
            $this->decided = true;
            if (!$this->decide($chunk)) {
                return -1;
            }
        }
        $length = strlen($chunk);
        if ($this->handle !== null) {
            $this->written += $length;
            if ($this->written > $this->maxDownloadBytes) {
                $this->abortReason = 'download larger than ' . $this->maxDownloadBytes . ' bytes';
                return -1;
            }
            return (int) fwrite($this->handle, $chunk);
        }
        if (strlen($this->body) + $length > $this->maxBytes) {
            $this->abortReason = 'response larger than ' . $this->maxBytes . ' bytes';
            return -1;
        }
        $this->body .= $chunk;
        return $length;
    }

    /** Close the download file (call once the transfer finished). */
    public function finish(bool $success): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
            if (!$success && $this->file !== null) {
                @unlink($this->file);
                $this->file = null;
            }
        }
    }

    private function decide(string $firstChunk): bool
    {
        $type = strtolower($this->headers['content-type'][0] ?? '');
        $disposition = strtolower($this->headers['content-disposition'][0] ?? '');
        $sniffable = $type === '' || str_starts_with($type, 'application/octet-stream') || str_starts_with($type, 'binary/');
        $looksText = (bool) preg_match('/^\s*(<!doctype html|<html|<head|<body|<\?xml|[{\[])/i', substr($firstChunk, 0, 512));
        $isText = $this->acceptTypes === [] ? true : (($sniffable && $looksText) || ($type !== '' && $this->accepted($type)));
        $attachment = str_starts_with($disposition, 'attachment');

        if ($this->downloadDir !== null && (!$isText || $attachment || ($this->acceptTypes === [] && !$this->isMarkup($type, $looksText)))) {
            return $this->openDownload($type);
        }
        if ($isText) {
            return true;
        }
        $this->abortReason = 'skipped content type ' . trim(explode(';', $type)[0]);
        return false;
    }

    private function isMarkup(string $type, bool $looksText): bool
    {
        return $looksText || str_contains($type, 'html') || str_contains($type, 'xml') || str_contains($type, 'json') || str_starts_with($type, 'text/');
    }

    private function openDownload(string $type): bool
    {
        $dir = $this->downloadDir;
        if ($dir === null || (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir))) {
            $this->abortReason = 'cannot create downloads directory';
            return false;
        }
        $name = self::filename($this->headers['content-disposition'][0] ?? '', $this->url, $type);
        $path = rtrim($dir, '/') . '/' . $name;
        if (file_exists($path)) {
            $dot = strrpos($name, '.');
            $path = rtrim($dir, '/') . '/' . ($dot === false ? $name : substr($name, 0, $dot)) . '-' . substr(md5($this->url . microtime()), 0, 6) . ($dot === false ? '' : substr($name, $dot));
        }
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            $this->abortReason = 'cannot open download file';
            return false;
        }
        $this->handle = $handle;
        $this->file = $path;
        return true;
    }

    /** crawl4ai filename rule: RFC 5987 filename*, then filename=, then URL basename, then download_<md5>. */
    public static function filename(string $disposition, string $url, string $type): string
    {
        $name = '';
        if (preg_match("/filename\\*\\s*=\\s*([\\w-]+)''([^;]+)/i", $disposition, $m)) {
            $name = rawurldecode(trim($m[2], " \"'"));
        } elseif (preg_match('/filename\s*=\s*"?([^";]+)"?/i', $disposition, $m)) {
            $name = trim($m[1]);
        }
        if ($name === '') {
            $name = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        }
        $name = preg_replace('/[^\w.\- ()+]/u', '_', basename($name)) ?? '';
        $name = trim($name, '. ');
        if ($name === '') {
            $ext = match (true) {
                str_contains($type, 'pdf') => '.pdf', str_contains($type, 'zip') => '.zip', str_contains($type, 'png') => '.png',
                str_contains($type, 'jpeg') => '.jpg', str_contains($type, 'gif') => '.gif', str_contains($type, 'webp') => '.webp',
                str_contains($type, 'csv') => '.csv', str_contains($type, 'json') => '.json', default => '.bin',
            };
            $name = 'download_' . substr(md5($url), 0, 10) . $ext;
        }
        return mb_substr($name, 0, 180);
    }

    private function accepted(string $type): bool
    {
        foreach ($this->acceptTypes as $accept) {
            if (str_contains($type, $accept)) {
                return true;
            }
        }
        return false;
    }
}
