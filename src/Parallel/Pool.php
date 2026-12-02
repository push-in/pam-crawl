<?php

declare(strict_types=1);

namespace Pam\Crawl\Parallel;

/**
 * Process pool for CPU-bound crawl work (parsing, Markdown, extraction), which a
 * single PHP process — or crawl4ai's single Python process — can't scale past one core.
 *
 * The parent hands out batches of items on demand (work stealing), so a slow
 * batch never stalls the others; workers stream results back as they finish.
 * Requires ext-pcntl and ext-sockets semantics via stream_socket_pair; without
 * pcntl (Windows, FPM) it degrades to running inline in the current process.
 */
final class Pool
{
    private const int HEADER = 4;

    /**
     * @template TIn
     * @template TOut
     * @param iterable<TIn> $items
     * @param \Closure(list<TIn>): iterable<TOut> $work runs in a worker for each batch; yields results
     * @param ?\Closure(): void $onFork called once in each worker right after fork (reset shared handles)
     * @return \Generator<int, TOut>
     */
    public static function map(iterable $items, \Closure $work, int $workers, int $batch = 64, ?\Closure $onFork = null): \Generator
    {
        if ($workers <= 1 || !self::supported()) {
            foreach (self::batches($items, $batch) as $chunk) {
                foreach ($work($chunk) as $result) {
                    yield $result;
                }
            }
            return;
        }

        $children = [];
        try {
            for ($i = 0; $i < $workers; ++$i) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    throw new \RuntimeException('Cannot create worker socket pair.');
                }
                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($pair[0]);
                    fclose($pair[1]);
                    break;
                }
                if ($pid === 0) {
                    fclose($pair[0]);
                    foreach ($children as $child) {
                        fclose($child['socket']);
                    }
                    self::worker($pair[1], $work, $onFork);
                }
                fclose($pair[1]);
                $children[$pid] = ['socket' => $pair[0], 'busy' => false, 'buffer' => ''];
            }
            if ($children === []) {
                foreach (self::batches($items, $batch) as $chunk) {
                    foreach ($work($chunk) as $result) {
                        yield $result;
                    }
                }
                return;
            }

            $source = self::batches($items, $batch);
            $source->rewind();
            $exhausted = false;
            $assign = static function (array &$child) use ($source, &$exhausted): void {
                if ($exhausted || !$source->valid()) {
                    $exhausted = true;
                    return;
                }
                self::send($child['socket'], ['batch', $source->current()]);
                $source->next();
                $child['busy'] = true;
            };
            foreach ($children as &$child) {
                $assign($child);
            }
            unset($child);

            while (true) {
                $busy = array_filter($children, static fn (array $c): bool => $c['busy']);
                if ($busy === []) {
                    break;
                }
                $read = array_map(static fn (array $c) => $c['socket'], $busy);
                $write = $except = null;
                if (@stream_select($read, $write, $except, 1) === false) {
                    continue;
                }
                foreach ($read as $socket) {
                    $pid = array_search($socket, array_map(static fn (array $c) => $c['socket'], $children), true);
                    if ($pid === false) {
                        continue;
                    }
                    $chunk = fread($socket, 1 << 20);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($socket)) {
                            $children[$pid]['busy'] = false;
                            throw new \RuntimeException("Worker {$pid} exited unexpectedly.");
                        }
                        continue;
                    }
                    $children[$pid]['buffer'] .= $chunk;
                    while (($message = self::take($children[$pid]['buffer'])) !== null) {
                        [$type, $payload] = $message;
                        if ($type === 'result') {
                            yield $payload;
                        } elseif ($type === 'error') {
                            throw new \RuntimeException('Worker failed: ' . (is_string($payload) ? $payload : 'unknown error'));
                        } elseif ($type === 'done') {
                            $children[$pid]['busy'] = false;
                            $assign($children[$pid]);
                        }
                    }
                }
            }
        } finally {
            foreach ($children as $pid => $child) {
                @self::send($child['socket'], ['exit', null]);
                fclose($child['socket']);
            }
            foreach (array_keys($children) as $pid) {
                // reap only our own children; give them a moment, then force
                $deadline = microtime(true) + 5;
                while (pcntl_waitpid($pid, $status, WNOHANG) === 0 && microtime(true) < $deadline) {
                    usleep(10_000);
                }
                if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $status);
                }
            }
        }
    }

    public static function supported(): bool
    {
        return \function_exists('pcntl_fork') && \function_exists('posix_kill') && \function_exists('stream_socket_pair') && PHP_OS_FAMILY !== 'Windows';
    }

    public static function cores(): int
    {
        $n = 0;
        if (is_readable('/proc/cpuinfo')) {
            $n = substr_count((string) file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1;
        }
        return max(1, $n);
    }

    /**
     * @param resource $socket
     * @param \Closure(list<mixed>): iterable<mixed> $work
     */
    private static function worker($socket, \Closure $work, ?\Closure $onFork): never
    {
        $code = 0;
        try {
            if ($onFork !== null) {
                $onFork();
            }
            $buffer = '';
            while (true) {
                $chunk = fread($socket, 1 << 20);
                if ($chunk === '' || $chunk === false) {
                    if (feof($socket)) {
                        break;
                    }
                    $r = [$socket];
                    $w = $e = null;
                    @stream_select($r, $w, $e, 1);
                    continue;
                }
                $buffer .= $chunk;
                while (($message = self::take($buffer)) !== null) {
                    [$type, $payload] = $message;
                    if ($type === 'exit') {
                        break 2;
                    }
                    foreach ($work(is_array($payload) ? array_values($payload) : []) as $result) {
                        self::send($socket, ['result', $result]);
                    }
                    self::send($socket, ['done', null]);
                }
            }
        } catch (\Throwable $e) {
            @self::send($socket, ['error', $e::class . ': ' . $e->getMessage()]);
            $code = 1;
        }
        fclose($socket);
        // skip parent's shutdown handlers/destructors (open files, DB handles) in the child
        posix_kill((int) getmypid(), $code === 0 ? SIGTERM : SIGKILL);
        exit($code);
    }

    /** @param resource $socket */
    private static function send($socket, mixed $message): void
    {
        $data = serialize($message);
        $frame = pack('N', strlen($data)) . $data;
        for ($written = 0, $length = strlen($frame); $written < $length;) {
            $n = fwrite($socket, substr($frame, $written));
            if ($n === false || $n === 0) {
                $r = null;
                $w = [$socket];
                $e = null;
                if (@stream_select($r, $w, $e, 5) === 0) {
                    throw new \RuntimeException('Worker socket write timed out.');
                }
                continue;
            }
            $written += $n;
        }
    }

    /** @return array{string, mixed}|null */
    private static function take(string &$buffer): ?array
    {
        if (strlen($buffer) < self::HEADER) {
            return null;
        }
        $header = unpack('N', substr($buffer, 0, self::HEADER));
        $length = is_array($header) && is_int($header[1] ?? null) ? $header[1] : 0;
        if (strlen($buffer) < self::HEADER + $length) {
            return null;
        }
        $message = unserialize(substr($buffer, self::HEADER, $length), ['allowed_classes' => true]);
        $buffer = substr($buffer, self::HEADER + $length);
        return is_array($message) && isset($message[0]) && is_string($message[0]) ? [$message[0], $message[1] ?? null] : null;
    }

    /**
     * @template T
     * @param iterable<T> $items
     * @return \Generator<int, list<T>>
     */
    private static function batches(iterable $items, int $size): \Generator
    {
        $chunk = [];
        foreach ($items as $item) {
            $chunk[] = $item;
            if (count($chunk) >= $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }
}
