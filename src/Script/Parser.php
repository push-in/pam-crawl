<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/**
 * Hand-written equivalent of crawl4ai's Lark LALR grammar for C4A-Script, with a
 * contextual lexer: each position only accepts the terminals the grammar allows
 * there (so `TYPE CLICK` types the word "CLICK"), newlines and blanks are ignored
 * everywhere, and errors carry the same token / expected-terminal information
 * crawl4ai turns into error codes.
 *
 * @internal
 */
final class Parser
{
    /** Keywords that start a command. */
    private const array COMMAND_KEYWORDS = ['WAIT', 'GO', 'RELOAD', 'BACK', 'FORWARD', 'CLICK', 'DOUBLE_CLICK', 'RIGHT_CLICK',
        'MOVE', 'DRAG', 'SCROLL', 'TYPE', 'CLEAR', 'SET', 'PRESS', 'KEY_DOWN', 'KEY_UP', 'EVAL', 'SETVAR', 'IF', 'REPEAT'];
    private const array KEYWORDS = [...self::COMMAND_KEYWORDS, 'PROC', 'ENDPROC', 'USE', 'THEN', 'ELSE', 'NOT', 'EXISTS'];
    private const array PUNCT = ['(' => 'LPAR', ')' => 'RPAR', ',' => 'COMMA', '=' => 'EQUAL'];
    private const string COMMENT = '__ANON_0';
    private const array PATTERNS = [
        'BACKTICK_STRING' => '/`[^`]*`/Au',
        'ESCAPED_STRING' => '/".*?(?<!\\\\)(?:\\\\\\\\)*?"/Au',
        'NUMBER' => '/(?:[0-9]+[eE][+-]?[0-9]+|(?:[0-9]+\.(?:[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?|[0-9]+)/A',
        'NAME' => '/\$?[A-Za-z_][A-Za-z0-9_]*/A',
        'URL' => '#(?:http|https)://[^\s]+#Au',
        'DIR' => '/(?:UP|DOWN|LEFT|RIGHT)/Ai',
        'WORD' => '/[A-Za-z0-9+]+/A',
        self::COMMENT => '/#.*/Au',
    ];
    /** Lark's root-lexer order, used to name the offending token in errors. */
    private const array ROOT_ORDER = ['NUMBER', 'NAME', 'URL', 'ESCAPED_STRING', 'WORD', 'BACKTICK_STRING', self::COMMENT, 'DIR'];

    private string $src;
    private int $len;
    private int $pos = 0;
    private ?Token $last = null;
    /** @var list<int> byte offsets where lines start */
    private array $lineStarts = [0];

    public function __construct(string $source)
    {
        $this->src = mb_check_encoding($source, 'UTF-8') ? $source : mb_scrub($source, 'UTF-8');
        $this->len = strlen($this->src);
        $offset = 0;
        while (($nl = strpos($this->src, "\n", $offset)) !== false) {
            $this->lineStarts[] = $offset = $nl + 1;
        }
    }

    /** @return list<Cmd|Proc> */
    public function parse(): array
    {
        $items = $this->lines(false);
        return $items;
    }

    // ---- terminal sets (named as Lark names them) --------------------------

    /** @return list<string> */
    private static function commandStart(): array
    {
        return [...self::COMMAND_KEYWORDS, 'NAME'];
    }

    /** @return list<string> */
    private static function lineStart(): array
    {
        return [...self::commandStart(), 'PROC', 'USE', self::COMMENT];
    }

    /**
     * Lookahead set after any complete command. LALR merges the states that end a
     * "Missing comma" hint fires for junk after a command).
     * "Missing closing parenthesis" hint fires for junk after a command).
     *
     * @return list<string>
     */
    private static function afterCommand(): array
    {
        return [...self::lineStart(), 'ENDPROC', '$END', 'ELSE', 'COMMA'];
    }

    // ---- grammar -----------------------------------------------------------

    /** @return list<Cmd|Proc> */
    private function lines(bool $inProc): array
    {
        $context = [...self::lineStart(), $inProc ? 'ENDPROC' : '$END'];
        $lex = $context;
        $items = [];
        while (true) {
            $tok = $this->peek($lex);
            if (!in_array($tok->type, $context, true)) {
                throw Failure::token($tok, $context);
            }
            if ($tok->type === '$END' || $tok->type === 'ENDPROC') {
                return $items;
            }
            switch ($tok->type) {
                case 'PROC':
                    $this->consume($tok);
                    $name = $this->expect(['NAME']);
                    $body = $this->lines(true);
                    $this->consume($this->peek(['ENDPROC']));
                    // nested PROCs are dropped from the body, like crawl4ai
                    $items[] = new Proc($name->value, array_values(array_filter($body, static fn (Cmd|Proc $b): bool => $b instanceof Cmd)));
                    $lex = [...self::lineStart(), 'ENDPROC', '$END'];
                    break;
                case 'USE':
                    $this->consume($tok);
                    $items[] = new Cmd('INCLUDE', [self::strip($this->expect(['ESCAPED_STRING'])->value)]);
                    $lex = [...self::lineStart(), 'ENDPROC', '$END'];
                    break;
                case self::COMMENT:
                    $this->consume($tok);
                    $items[] = new Cmd('NOP');
                    $lex = [...self::lineStart(), 'ENDPROC', '$END'];
                    break;
                default:
                    $items[] = $this->command($tok);
                    $lex = self::afterCommand();
            }
        }
    }

    private function command(Token $tok): Cmd
    {
        $this->consume($tok);
        switch ($tok->type) {
            case 'WAIT':
                $arg = $this->expect(['ESCAPED_STRING', 'BACKTICK_STRING', 'NUMBER']);
                $timeout = $this->optionalNumber();
                $value = $arg->value;
                if ($arg->type === 'NUMBER') {
                    $payload = [(float) $value, 'seconds'];
                } elseif ($arg->type === 'ESCAPED_STRING') {
                    $payload = [self::strip($value), 'text'];
                } else {
                    $payload = [self::strip($value), 'selector'];
                }
                return new Cmd('WAIT', [$payload, $timeout !== null ? self::toInt($timeout->value, 'wait_cmd') : null]);
            case 'GO':
                return new Cmd('GO', [$this->expect(['URL'])->value]);
            case 'RELOAD':
            case 'BACK':
            case 'FORWARD':
                return new Cmd($tok->type);
            case 'CLICK':
            case 'DOUBLE_CLICK':
            case 'RIGHT_CLICK':
                $op = ['CLICK' => 'CLICK', 'DOUBLE_CLICK' => 'DBLCLICK', 'RIGHT_CLICK' => 'RIGHTCLICK'][$tok->type];
                $rule = strtolower($tok->type);
                $first = $this->expect(['BACKTICK_STRING', 'NUMBER']);
                if ($first->type === 'BACKTICK_STRING') {
                    return new Cmd($op, [['selector', self::strip($first->value)]]);
                }
                $y = $this->expect(['NUMBER']);
                return new Cmd($op, [['coords', self::toInt($first->value, $rule), self::toInt($y->value, $rule)]]);
            case 'MOVE':
                return new Cmd('MOVE', [$this->coords()]);
            case 'DRAG':
                return new Cmd('DRAG', [$this->coords(), $this->coords()]);
            case 'SCROLL':
                $dir = $this->expect(['DIR']);
                $amount = $this->optionalNumber();
                return new Cmd('SCROLL', [strtoupper($dir->value), $amount !== null ? self::toInt($amount->value, 'scroll') : 500]);
            case 'TYPE':
                return new Cmd('TYPE', [self::strip($this->expect(['ESCAPED_STRING', 'NAME'])->value)]);
            case 'CLEAR':
                return new Cmd('CLEAR', [self::strip($this->expect(['BACKTICK_STRING'])->value)]);
            case 'SET':
                $sel = $this->expect(['BACKTICK_STRING']);
                $val = $this->expect(['ESCAPED_STRING', 'BACKTICK_STRING', 'NAME']);
                return new Cmd('SET', [self::strip($sel->value), self::strip($val->value)]);
            case 'PRESS':
            case 'KEY_DOWN':
            case 'KEY_UP':
                return new Cmd(str_replace('_', '', $tok->type), [$this->expect(['WORD'])->value]);
            case 'EVAL':
                return new Cmd('EVAL', [self::strip($this->expect(['BACKTICK_STRING'])->value)]);
            case 'SETVAR':
                $name = $this->expect(['NAME']);
                $this->expect(['EQUAL']);
                $value = $this->expect(['ESCAPED_STRING', 'BACKTICK_STRING', 'NUMBER']);
                return new Cmd('SETVAR', [$name->value, self::strip($value->value)]);
            case 'IF':
                $this->expect(['LPAR']);
                $condition = $this->condition();
                $this->expect(['RPAR']);
                $this->expect(['THEN']);
                $then = $this->command($this->peek(self::commandStart()));
                $else = null;
                $next = $this->peek(self::afterCommand());
                if ($next->type === 'ELSE') {
                    $this->consume($next);
                    $else = $this->command($this->peek(self::commandStart()));
                }
                return new Cmd('IF', [$condition, $then, $else]);
            case 'REPEAT':
                $this->expect(['LPAR']);
                $body = $this->command($this->peek(self::commandStart()));
                $comma = $this->peek(self::afterCommand());
                if ($comma->type !== 'COMMA') {
                    throw Failure::token($comma, ['COMMA']);
                }
                $this->consume($comma);
                $count = $this->expect(['NUMBER', 'BACKTICK_STRING']);
                $this->expect(['RPAR']);
                return new Cmd('REPEAT', [$body, $count->value]);
            default: // NAME: procedure call
                return new Cmd('CALL', [$tok->value]);
        }
    }

    /** @return array{0: string, 1: mixed} */
    private function condition(): array
    {
        $tok = $this->expect(['NOT', 'EXISTS', 'BACKTICK_STRING']);
        return match ($tok->type) {
            'NOT' => ['NOT', $this->condition()],
            'EXISTS' => ['EXISTS', self::strip($this->expect(['BACKTICK_STRING'])->value)],
            default => ['JS', self::strip($tok->value)],
        };
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function coords(): array
    {
        $x = $this->expect(['NUMBER']);
        $y = $this->expect(['NUMBER']);
        return ['coords', self::toInt($x->value, 'coords'), self::toInt($y->value, 'coords')];
    }

    private function optionalNumber(): ?Token
    {
        $next = $this->peek([...self::afterCommand(), 'NUMBER']);
        if ($next->type !== 'NUMBER') {
            return null;
        }
        $this->consume($next);
        return $next;
    }

    // ---- lexer -------------------------------------------------------------

    /** @param list<string> $accepted */
    private function expect(array $accepted): Token
    {
        $tok = $this->peek($accepted);
        $this->consume($tok);
        return $tok;
    }

    private function consume(Token $tok): void
    {
        if ($tok->type !== '$END') {
            $this->pos = $tok->end;
            $this->last = $tok;
        }
    }

    /**
     * Next token among $accepted terminals (not consumed). Like Lark's contextual
     * lexer, a miss is re-lexed with every terminal to report UnexpectedToken, or
     * UnexpectedCharacters when nothing matches at all.
     *
     * @param list<string> $accepted
     */
    private function peek(array $accepted): Token
    {
        $pos = $this->skipBlanks($this->pos);
        if ($pos >= $this->len) {
            $tok = $this->last !== null
                ? new Token('$END', '', $this->last->offset, $this->last->offset, $this->last->line, $this->last->column)
                : new Token('$END', '', 0, 0, 1, 1);
            if (!in_array('$END', $accepted, true)) {
                throw Failure::token($tok, $accepted);
            }
            return $tok;
        }
        $tok = $this->scan($pos, $accepted, false);
        if ($tok !== null) {
            return $tok;
        }
        $root = $this->scan($pos, [...array_keys(self::PATTERNS), ...self::KEYWORDS, ...array_values(self::PUNCT)], true);
        if ($root !== null) {
            throw Failure::token($root, $accepted);
        }
        [$line, $column] = $this->position($pos);
        throw Failure::chars($line, $column, mb_substr(substr($this->src, $pos, 4), 0, 1));
    }

    /** @param list<string> $accepted */
    private function scan(int $pos, array $accepted, bool $root): ?Token
    {
        $set = array_flip($accepted);
        $order = $root ? self::ROOT_ORDER : ['BACKTICK_STRING', 'ESCAPED_STRING', 'NUMBER', 'NAME', 'URL', 'DIR', 'WORD', self::COMMENT];
        foreach ($order as $type) {
            if (!isset($set[$type]) || preg_match(self::PATTERNS[$type], $this->src, $m, 0, $pos) !== 1) {
                continue;
            }
            $value = $m[0];
            // keywords are matched as NAME/WORD and renamed when they are acceptable here
            if (($type === 'NAME' || $type === 'WORD') && in_array($value, self::KEYWORDS, true) && isset($set[$value])) {
                $type = $value;
            }
            return $this->token($type, $value, $pos);
        }
        foreach (self::PUNCT as $char => $type) {
            if (isset($set[$type]) && $this->src[$pos] === $char) {
                return $this->token($type, $char, $pos);
            }
        }
        foreach (self::KEYWORDS as $keyword) {
            if (isset($set[$keyword]) && substr_compare($this->src, $keyword, $pos, strlen($keyword)) === 0) {
                return $this->token($keyword, $keyword, $pos);
            }
        }
        return null;
    }

    private function token(string $type, string $value, int $pos): Token
    {
        [$line, $column] = $this->position($pos);
        return new Token($type, $value, $pos, $pos + strlen($value), $line, $column);
    }

    private function skipBlanks(int $pos): int
    {
        while ($pos < $this->len) {
            $c = $this->src[$pos];
            if ($c === ' ' || $c === "\t" || $c === "\n") {
                ++$pos;
            } elseif ($c === "\r" && ($this->src[$pos + 1] ?? '') === "\n") {
                $pos += 2;
            } else {
                break;
            }
        }
        return $pos;
    }

    /** @return array{int, int} 1-based line and column (in characters) */
    private function position(int $offset): array
    {
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->lineStarts[$mid] <= $offset) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $start = $this->lineStarts[$lo];
        return [$lo + 1, mb_strlen(substr($this->src, $start, $offset - $start), 'UTF-8') + 1];
    }

    private static function strip(string $s): string
    {
        $n = strlen($s);
        if ($n >= 2 && (($s[0] === '"' && $s[$n - 1] === '"') || ($s[0] === '`' && $s[$n - 1] === '`'))) {
            return substr($s, 1, -1);
        }
        return $s;
    }

    /** Python int() of a NUMBER token; floats fail like crawl4ai's transformer does. */
    private static function toInt(string $value, string $rule): int
    {
        if (preg_match('/^[0-9]+$/', $value) !== 1) {
            throw Failure::other("Error trying to process rule \"{$rule}\":\n\ninvalid literal for int() with base 10: Token('NUMBER', '{$value}')");
        }
        return (int) $value;
    }
}
