<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/**
 * crawl4ai c4ai_script.Compiler: parse (expanding USE includes), collect PROCs,
 * inline calls, apply SETVAR substitutions, then emit one JavaScript snippet per
 * command. The emitted strings are byte-identical to crawl4ai's, including the
 * textwrap.dedent() quirks of its templates.
 *
 * @internal
 */
final class Compiler
{
    private const int MAX_DEPTH = 200;

    /** @var array<string, string> */
    private array $vars = [];
    /** @var array<string, Proc> */
    private array $procs = [];
    private readonly string $root;

    public function __construct(?string $root = null, private readonly bool $includes = true)
    {
        $this->root = rtrim($root ?? (getcwd() ?: '.'), '/');
    }

    /** @return list<string> */
    public function compile(string $text): array
    {
        $ir = $this->parseWithIncludes($text);
        $ir = $this->collectProcs($ir);
        $ir = $this->inlineCalls($ir);
        $ir = $this->applySetVars($ir);
        $out = [];
        foreach ($ir as $cmd) {
            if ($cmd->op !== 'NOP') {
                $out[] = $this->emit($cmd);
            }
        }
        return $out;
    }

    // ---- passes --------------------------------------------------------------

    /**
     * @param array<string, true> $seen
     * @return list<Cmd|Proc>
     */
    private function parseWithIncludes(string $text, array &$seen = []): array
    {
        $out = [];
        foreach ((new Parser($text))->parse() as $item) {
            if (!($item instanceof Cmd) || $item->op !== 'INCLUDE') {
                $out[] = $item;
                continue;
            }
            if (!$this->includes) {
                throw Failure::value('USE is disabled: ' . $item->str(0));
            }
            $path = self::resolve($this->root, $item->str(0));
            if (isset($seen[$path])) {
                throw Failure::value("Circular include {$path}");
            }
            $seen[$path] = true;
            $content = is_file($path) ? @file_get_contents($path) : false;
            if ($content === false) {
                throw Failure::other("[Errno 2] No such file or directory: '{$path}'");
            }
            array_push($out, ...$this->parseWithIncludes($content, $seen));
        }
        return $out;
    }

    /** pathlib `(root / path).resolve()`: absolute, normalized, symlinks resolved when the file exists. */
    private static function resolve(string $root, string $path): string
    {
        $full = str_starts_with($path, '/') ? $path : $root . '/' . $path;
        $real = realpath($full);
        if ($real !== false) {
            return $real;
        }
        $parts = [];
        foreach (explode('/', $full) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
            } else {
                $parts[] = $part;
            }
        }
        return '/' . implode('/', $parts);
    }

    /**
     * @param list<Cmd|Proc> $ir
     * @return list<Cmd>
     */
    private function collectProcs(array $ir): array
    {
        $out = [];
        foreach ($ir as $item) {
            if ($item instanceof Proc) {
                $this->procs[$item->name] = $item;
            } else {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * @param list<Cmd> $ir
     * @return list<Cmd>
     */
    private function inlineCalls(array $ir, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw Failure::other('maximum recursion depth exceeded while calling a Python object');
        }
        $out = [];
        foreach ($ir as $cmd) {
            if ($cmd->op !== 'CALL') {
                $out[] = $cmd;
                continue;
            }
            $proc = $this->procs[$cmd->str(0)] ?? throw Failure::value("Unknown procedure '{$cmd->str(0)}'");
            array_push($out, ...$this->inlineCalls($proc->body, $depth + 1));
        }
        return $out;
    }

    /**
     * @param list<Cmd> $ir
     * @return list<Cmd>
     */
    private function applySetVars(array $ir): array
    {
        $out = [];
        foreach ($ir as $cmd) {
            if ($cmd->op === 'SETVAR') {
                $this->vars[ltrim($cmd->str(0), '$')] = $cmd->str(1);
                continue;
            }
            if (in_array($cmd->op, ['TYPE', 'EVAL', 'SET'], true)) {
                $cmd->args = array_map(fn (mixed $a): mixed => is_string($a)
                    ? (string) preg_replace_callback('/(*UCP)\$(\w+)/u', fn (array $m): string => $this->vars[$m[1]] ?? $m[0], $a)
                    : $a, $cmd->args);
            }
            $out[] = $cmd;
        }
        return $out;
    }

    // ---- JavaScript emitter -----------------------------------------------------

    private function emit(Cmd $cmd): string
    {
        $a = $cmd->args;
        switch ($cmd->op) {
            case 'GO':
                return "window.location.href = '{$cmd->str(0)}';";
            case 'RELOAD':
                return 'window.location.reload();';
            case 'BACK':
                return 'window.history.back();';
            case 'FORWARD':
                return 'window.history.forward();';
            case 'WAIT':
                $payload = is_array($a[0] ?? null) ? $a[0] : [0.0, 'seconds'];
                $arg = $payload[0] ?? '';
                $kind = $payload[1] ?? 'seconds';
                $timeout = $cmd->int(1) ?: 10;
                if ($kind === 'seconds') {
                    return 'await new Promise(r=>setTimeout(r,' . self::pyFloat(is_float($arg) ? $arg : 0.0) . '*1000));';
                }
                $arg = is_string($arg) ? $arg : '';
                $max = $timeout * 1000;
                if ($kind === 'selector') {
                    $sel = str_replace(['\\', "'"], ['\\\\', "\\'"], $arg);
                    return self::block(16, [
                        [20, 'await new Promise((res,rej)=>{'],
                        [22, "const max = {$max}, t0 = performance.now();"],
                        [22, 'const id = setInterval(()=>{'],
                        [24, "if(document.querySelector('{$sel}')){clearInterval(id);res();}"],
                        [24, "else if(performance.now()-t0>max){clearInterval(id);rej('WAIT selector timeout');}"],
                        [22, '},100);'],
                        [20, '});'],
                    ]);
                }
                $txt = str_replace('`', '\\`', $arg);
                return self::block(16, [
                    [20, 'await new Promise((res,rej)=>{'],
                    [22, "const max={$max},t0=performance.now();"],
                    [22, 'const id=setInterval(()=>{'],
                    [24, "if(document.body.innerText.includes(`{$txt}`)){clearInterval(id);res();}"],
                    [24, "else if(performance.now()-t0>max){clearInterval(id);rej('WAIT text timeout');}"],
                    [22, '},100);'],
                    [20, '});'],
                ]);
            case 'CLICK':
            case 'DBLCLICK':
            case 'RIGHTCLICK':
                $target = is_array($a[0] ?? null) ? array_values($a[0]) : [];
                if (($target[0] ?? '') === 'coords') {
                    // crawl4ai ignores the event type for coordinates (always a left click)
                    return self::click('document.elementFromPoint(' . self::scalar($target[1] ?? 0) . ',' . self::scalar($target[2] ?? 0) . ')', 'click', 0, 1);
                }
                $sel = str_replace("'", "\\'", self::scalar($target[1] ?? ''));
                return self::click("document.querySelector('{$sel}')",
                    ['CLICK' => 'click', 'DBLCLICK' => 'dblclick', 'RIGHTCLICK' => 'contextmenu'][$cmd->op],
                    $cmd->op === 'RIGHTCLICK' ? 2 : 0,
                    $cmd->op === 'DBLCLICK' ? 2 : 1);
            case 'MOVE':
                [, $x, $y] = self::coords($a[0] ?? null);
                return self::block(12, [[16, "document.dispatchEvent(new MouseEvent('mousemove',{clientX:{$x},clientY:{$y},bubbles:true}));"]]);
            case 'DRAG':
                [, $x1, $y1] = self::coords($a[0] ?? null);
                [, $x2, $y2] = self::coords($a[1] ?? null);
                return self::block(12, [
                    [16, '(()=>{'],
                    [18, "const s=document.elementFromPoint({$x1},{$y1});"],
                    [18, 'if(!s) return;'],
                    [18, "s.dispatchEvent(new MouseEvent('mousedown',{bubbles:true,clientX:{$x1},clientY:{$y1}}));"],
                    [18, "document.dispatchEvent(new MouseEvent('mousemove',{bubbles:true,clientX:{$x2},clientY:{$y2}}));"],
                    [18, "document.dispatchEvent(new MouseEvent('mouseup',  {bubbles:true,clientX:{$x2},clientY:{$y2}}));"],
                    [16, '})();'],
                ]);
            case 'SCROLL':
                $amt = $cmd->int(1);
                [$dx, $dy] = ['UP' => [0, -$amt], 'DOWN' => [0, $amt], 'LEFT' => [-$amt, 0], 'RIGHT' => [$amt, 0]][$cmd->str(0)] ?? [0, $amt];
                return "window.scrollBy({$dx},{$dy});";
            case 'TYPE':
                $txt = str_replace("'", "\\'", $cmd->str(0));
                return self::block(12, [
                    [16, '(()=>{'],
                    [18, 'const el=document.activeElement;'],
                    [18, 'if(el){'],
                    [20, "el.value += '{$txt}';"],
                    [20, "el.dispatchEvent(new Event('input',{bubbles:true}));"],
                    [18, '}'],
                    [16, '})();'],
                ]);
            case 'CLEAR':
                $sel = str_replace("'", "\\'", $cmd->str(0));
                return self::block(12, [
                    [16, '(()=>{'],
                    [18, "const el=document.querySelector('{$sel}');"],
                    [18, "if(el && 'value' in el){"],
                    [20, "el.value = '';"],
                    [20, "el.dispatchEvent(new Event('input',{bubbles:true}));"],
                    [20, "el.dispatchEvent(new Event('change',{bubbles:true}));"],
                    [18, '}'],
                    [16, '})();'],
                ]);
            case 'SET':
                $sel = str_replace("'", "\\'", $cmd->str(0));
                $val = str_replace("'", "\\'", $cmd->str(1));
                return self::block(12, [
                    [16, '(()=>{'],
                    [18, "const el=document.querySelector('{$sel}');"],
                    [18, "if(el && 'value' in el){"],
                    [20, "el.value = '';"],
                    [20, 'el.focus&&el.focus();'],
                    [20, "el.value = '{$val}';"],
                    [20, "el.dispatchEvent(new Event('input',{bubbles:true}));"],
                    [20, "el.dispatchEvent(new Event('change',{bubbles:true}));"],
                    [18, '}'],
                    [16, '})();'],
                ]);
            case 'PRESS':
            case 'KEYDOWN':
            case 'KEYUP':
                $events = ['PRESS' => ['keydown', 'keyup'], 'KEYDOWN' => ['keydown'], 'KEYUP' => ['keyup']][$cmd->op];
                $key = $cmd->str(0);
                return implode(';', array_map(static fn (string $e): string => "document.dispatchEvent(new KeyboardEvent('{$e}',{key:'{$key}',bubbles:true}))", $events)) . ';';
            case 'EVAL':
                return self::block(12, [
                    [16, '(()=>{'],
                    [18, 'try {'],
                    [20, $cmd->str(0) . ';'],
                    [18, '} catch (e) {'],
                    [20, "console.error('C4A-Script EVAL error:', e);"],
                    [18, '}'],
                    [16, '})();'],
                ]);
            case 'IF':
                $condition = self::condition($a[0] ?? null);
                $then = $this->cmdOrProc($cmd->cmd(1));
                $else = $cmd->cmd(2);
                if ($else !== null) {
                    return self::block(16, [[20, "if ({$condition}) {"], [22, $then], [20, '} else {'], [22, $this->cmdOrProc($else)], [20, '}']]);
                }
                return self::block(16, [[20, "if ({$condition}) {"], [22, $then], [20, '}']]);
            case 'REPEAT':
                $count = $cmd->str(1);
                $body = $this->cmdOrProc($cmd->cmd(0));
                if ($count !== '' && ctype_digit($count)) {
                    return self::block(16, [[20, "for (let _i = 0; _i < {$count}; _i++) {"], [22, $body], [20, '}']]);
                }
                $expr = strlen($count) >= 2 && $count[0] === '`' && str_ends_with($count, '`') ? substr($count, 1, -1) : $count;
                return self::block(16, [
                    [20, '(()=>{'],
                    [22, "const _count = {$expr};"],
                    [22, "if (typeof _count === 'number') {"],
                    [24, 'for (let _i = 0; _i < _count; _i++) {'],
                    [26, $body],
                    [24, '}'],
                    [22, '} else if (_count) {'],
                    [24, $body],
                    [22, '}'],
                    [20, '})();'],
                ]);
        }
        throw Failure::value("Unhandled op {$cmd->op}");
    }

    private static function condition(mixed $condition): string
    {
        if (!is_array($condition)) {
            return '';
        }
        $type = $condition[0] ?? '';
        $value = $condition[1] ?? '';
        return match ($type) {
            'EXISTS' => "!!document.querySelector('" . self::scalar($value) . "')",
            'NOT' => '!(' . self::condition($value) . ')',
            default => self::scalar($value),
        };
    }

    private function cmdOrProc(?Cmd $cmd): string
    {
        if ($cmd === null) {
            return '';
        }
        if ($cmd->op !== 'CALL') {
            return $this->emit($cmd);
        }
        $proc = $this->procs[$cmd->str(0)] ?? throw Failure::value("Unknown procedure '{$cmd->str(0)}'");
        $parts = [];
        foreach ($proc->body as $c) {
            if ($c->op !== 'NOP') {
                $parts[] = $this->emit($c);
            }
        }
        return implode("\n", $parts);
    }

    private static function click(string $target, string $event, int $button, int $detail): string
    {
        return self::block(12, [
            [16, '(()=>{'],
            [18, "const el={$target};"],
            [18, 'if(el){'],
            [20, 'el.focus&&el.focus();'],
            [20, "el.dispatchEvent(new MouseEvent('{$event}',{bubbles:true,button:{$button},detail:{$detail}}));"],
            [18, '}'],
            [16, '})();'],
        ]);
    }

    /** @return array{string, int, int} */
    private static function coords(mixed $c): array
    {
        $c = is_array($c) ? array_values($c) : [];
        $x = $c[1] ?? 0;
        $y = $c[2] ?? 0;
        return ['coords', is_int($x) ? $x : 0, is_int($y) ? $y : 0];
    }

    private static function scalar(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * Rebuilds crawl4ai's indented f-string template and applies Python's
     * textwrap.dedent(...).strip(), so multi-line interpolations keep the same
     * (sometimes uneven) indentation crawl4ai produces.
     *
     * @param list<array{int, string}> $lines [indent, text]
     */
    private static function block(int $closingIndent, array $lines): string
    {
        $text = "\n" . implode("\n", array_map(static fn (array $l): string => str_repeat(' ', $l[0]) . $l[1], $lines)) . "\n" . str_repeat(' ', $closingIndent);
        return trim(self::dedent($text), " \t\n\r\x0B\x0C\x1C\x1D\x1E\x1F");
    }

    /** Python 3.10 textwrap.dedent. */
    public static function dedent(string $text): string
    {
        $text = (string) preg_replace('/^[ \t]+$/m', '', $text);
        preg_match_all('/(^[ \t]*)(?:[^ \t\n])/m', $text, $m);
        $margin = null;
        foreach ($m[1] as $indent) {
            if ($margin === null) {
                $margin = $indent;
            } elseif (str_starts_with($indent, $margin)) {
                continue;
            } elseif (str_starts_with($margin, $indent)) {
                $margin = $indent;
            } else {
                $n = min(strlen($margin), strlen($indent));
                for ($i = 0; $i < $n && $margin[$i] === $indent[$i]; ++$i);
                $margin = substr($margin, 0, $i);
            }
        }
        if ($margin === null || $margin === '') {
            return $text;
        }
        return (string) preg_replace('/^' . preg_quote($margin, '/') . '/m', '', $text);
    }

    /** Python repr() of a float (3.0, 0.5, 1e+16, 1.5e-05). */
    public static function pyFloat(float $f): string
    {
        if (is_nan($f)) {
            return 'nan';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'inf' : '-inf';
        }
        if ($f == 0.0) {
            return '0.0';
        }
        $repr = '';
        for ($p = 0; $p < 17; ++$p) {
            $repr = sprintf('%.' . $p . 'e', $f);
            if ((float) $repr === $f) {
                break;
            }
        }
        [$mantissa, $exp] = explode('e', $repr);
        $exp = (int) $exp;
        $sign = $mantissa[0] === '-' ? '-' : '';
        $digits = rtrim(str_replace(['-', '.'], '', $mantissa), '0');
        $digits = $digits === '' ? '0' : $digits;
        if ($exp < -4 || $exp >= 16) {
            $m = $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '');
            return $sign . $m . 'e' . ($exp < 0 ? '-' : '+') . str_pad((string) abs($exp), 2, '0', STR_PAD_LEFT);
        }
        if ($exp < 0) {
            return $sign . '0.' . str_repeat('0', -$exp - 1) . $digits;
        }
        $int = substr(str_pad($digits, $exp + 1, '0'), 0, $exp + 1);
        $frac = substr($digits, $exp + 1);
        return $sign . $int . '.' . ($frac === '' ? '0' : $frac);
    }
}
