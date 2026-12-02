<?php

declare(strict_types=1);

namespace Pam\Crawl\Server;

/**
 * File-backed message queues for MCP's legacy HTTP+SSE transport, shared by every
 * worker process: `GET /mcp/sse` opens a session (a directory) and streams what is
 * queued in it; `POST /mcp/messages/?session_id=` may land on any worker and pushes
 * its JSON-RPC response into the queue. Bounded: max sessions, queued messages and
 * bytes per session, stream lifetime (TTL) and heartbeat-based expiry.
 */
final class McpSessions
{
    private readonly string $dir;

    public function __construct(
        string $dir,
        /** longest life of one SSE stream, seconds (the PAM request timeout is raised to cover it) */
        public readonly int $ttl = 900,
        public readonly int $maxSessions = 64,
        public readonly int $maxQueued = 256,
        public readonly int $maxQueuedBytes = 16 * 1024 * 1024,
        /** a session whose stream has not polled for this long is dead (worker gone, client left) */
        public readonly int $idleTimeout = 30,
    ) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create MCP session directory {$dir}.");
        }
        $this->dir = rtrim($dir, '/');
    }

    public static function fromEnv(string $stateDir): self
    {
        $int = static fn (string $name, int $default): int => is_numeric(getenv($name)) ? max(1, (int) getenv($name)) : $default;
        return new self(
            $stateDir . '/mcp',
            ttl: $int('CRAWL_MCP_SSE_TTL', 900),
            maxSessions: $int('CRAWL_MCP_MAX_SESSIONS', 64),
            maxQueued: $int('CRAWL_MCP_MAX_QUEUED', 256),
        );
    }

    /** Opens a session; Busy when the cap is reached. */
    public function open(): string
    {
        $this->prune();
        if (count($this->sessions()) >= $this->maxSessions) {
            throw new Busy('Too many MCP SSE sessions, retry later.');
        }
        $id = bin2hex(random_bytes(16));
        $dir = $this->path($id);
        if (!@mkdir($dir, 0700) || @file_put_contents($dir . '/alive', (string) time()) === false) {
            throw new \RuntimeException('Cannot create the MCP session.');
        }
        return $id;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $id) === 1;
    }

    /** Whether a live stream is attached to the session. */
    public function alive(string $id): bool
    {
        if (!self::validId($id)) {
            return false;
        }
        clearstatcache(true, $this->path($id) . '/alive');
        $beat = @filemtime($this->path($id) . '/alive');
        return $beat !== false && time() - $beat <= $this->idleTimeout;
    }

    /** Stream side: marks the session alive (cheap, call on every poll). */
    public function heartbeat(string $id): void
    {
        @touch($this->path($id) . '/alive');
    }

    /** Queues one JSON-RPC message for the stream; Busy when the session queue is full. */
    public function push(string $id, string $message): void
    {
        if (!$this->alive($id)) {
            throw new \InvalidArgumentException('Unknown or expired MCP session.');
        }
        $files = $this->queued($id);
        $bytes = strlen($message);
        foreach ($files as $file) {
            $bytes += (int) @filesize($file);
        }
        if (count($files) >= $this->maxQueued || $bytes > $this->maxQueuedBytes) {
            throw new Busy('The MCP session queue is full; the client is not reading its SSE stream.');
        }
        $name = sprintf('%020d-%s', hrtime(true), bin2hex(random_bytes(3)));
        $tmp = $this->path($id) . '/' . $name . '.tmp';
        if (@file_put_contents($tmp, $message) === false || !@rename($tmp, $this->path($id) . '/' . $name . '.msg')) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot queue the MCP message.');
        }
    }

    /**
     * Takes queued messages in order (oldest first).
     * @return list<string>
     */
    public function pull(string $id, int $max = 32): array
    {
        $out = [];
        foreach (array_slice($this->queued($id), 0, $max) as $file) {
            $raw = @file_get_contents($file);
            @unlink($file);
            if ($raw !== false && $raw !== '') {
                $out[] = $raw;
            }
        }
        return $out;
    }

    public function exists(string $id): bool
    {
        return self::validId($id) && is_dir($this->path($id));
    }

    public function close(string $id): void
    {
        if (!self::validId($id)) {
            return;
        }
        $dir = $this->path($id);
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** Removes sessions whose stream stopped polling (or outlived the TTL). */
    public function prune(): int
    {
        $removed = 0;
        foreach ($this->sessions() as $id) {
            $beat = @filemtime($this->path($id) . '/alive');
            $created = (int) @file_get_contents($this->path($id) . '/alive'); // creation time; touch() keeps the content
            if ($beat === false || time() - $beat > $this->idleTimeout || ($created > 0 && time() - $created > $this->ttl + $this->idleTimeout)) {
                $this->close($id);
                ++$removed;
            }
        }
        return $removed;
    }

    /** @return list<string> session ids */
    public function sessions(): array
    {
        $ids = [];
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (self::validId(basename($dir))) {
                $ids[] = basename($dir);
            }
        }
        return $ids;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @return list<string> */
    private function queued(string $id): array
    {
        $files = glob($this->path($id) . '/*.msg') ?: [];
        sort($files, SORT_STRING);
        return $files;
    }

    private function path(string $id): string
    {
        return $this->dir . '/' . $id;
    }
}
