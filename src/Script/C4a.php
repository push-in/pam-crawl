<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/**
 * C4A-Script, crawl4ai's browser-automation DSL, compiled to the same JavaScript
 * snippets crawl4ai generates (feed them to RenderOptions::$js / Crawler::js()).
 *
 *   $result = C4a::compile("GO https://example.com\nWAIT `#search` 5\nCLICK `#search`\nTYPE \"php\"\nPRESS Enter");
 *   if ($result->success) { $crawler->js(...$result->js()); }
 *   else { echo $result->firstError()?->formattedMessage(); }
 *
 * Commands: GO, RELOAD, BACK, FORWARD, WAIT, CLICK, DOUBLE_CLICK, RIGHT_CLICK, MOVE, DRAG,
 * SCROLL, TYPE, CLEAR, SET, PRESS, KEY_DOWN, KEY_UP, EVAL, SETVAR, IF/THEN/ELSE (EXISTS,
 * NOT, `js`), REPEAT, PROC/ENDPROC + calls, USE "file", # comments.
 * Error codes: E001 missing THEN, E002 missing ")", E003 missing ",", E004 unexpected end
 * (missing ENDPROC), E005 undefined procedure, E006 selector without backticks,
 * E100/E101 file errors, E999 other.
 */
final class C4a
{
    public const array ERROR_CODES = [
        'missing_then' => 'E001',
        'missing_paren' => 'E002',
        'missing_comma' => 'E003',
        'missing_endproc' => 'E004',
        'undefined_proc' => 'E005',
        'missing_backticks' => 'E006',
        'invalid_command' => 'E007',
        'syntax_error' => 'E999',
    ];

    /**
     * @param string|list<string> $script source, or a list of lines
     * @param ?string $root directory USE includes resolve against (default: cwd)
     * @param bool $includes allow USE "file" (turn off for untrusted scripts)
     */
    public static function compile(string|array $script, ?string $root = null, bool $includes = true): CompileResult
    {
        $text = is_array($script) ? implode("\n", $script) : $script;
        $lines = explode("\n", $text);
        try {
            $js = (new Compiler($root, $includes))->compile($text);
            return new CompileResult(true, $js, metadata: ['lineCount' => count($lines), 'statementCount' => count($js)]);
        } catch (Failure $e) {
            return new CompileResult(false, errors: [self::error($e, $lines)], metadata: ['lineCount' => count($lines)]);
        }
    }

    /** @param string|list<string> $script */
    public static function validate(string|array $script, ?string $root = null, bool $includes = true): ValidationResult
    {
        $result = self::compile($script, $root, $includes);
        return new ValidationResult($result->success, $result->errors, $result->warnings);
    }

    /** Compile a .c4a file; USE paths resolve against its directory. */
    public static function compileFile(string $path, bool $includes = true): CompileResult
    {
        if (!is_file($path)) {
            return new CompileResult(false, errors: [new ErrorDetail(ErrorType::Runtime, 'E100', Severity::Error, "File not found: {$path}", 0, 0, '')]);
        }
        $script = @file_get_contents($path);
        if ($script === false) {
            $reason = error_get_last()['message'] ?? 'unreadable';
            return new CompileResult(false, errors: [new ErrorDetail(ErrorType::Runtime, 'E101', Severity::Error, "Error reading file: {$reason}", 0, 0, '')]);
        }
        return self::compile($script, dirname($path), $includes);
    }

    /**
     * Compiled JavaScript, or a CompileError carrying the line/column and suggestions.
     *
     * @param string|list<string> $script
     * @return list<string>
     */
    public static function js(string|array $script, ?string $root = null, bool $includes = true): array
    {
        $result = self::compile($script, $root, $includes);
        if (!$result->success) {
            throw new CompileError($result);
        }
        return $result->js();
    }

    /** @param list<string> $lines */
    private static function error(Failure $e, array $lines): ErrorDetail
    {
        return match ($e->kind) {
            'token' => self::unexpectedToken($e, $lines),
            'chars' => self::unexpectedChars($e, $lines),
            'value' => self::valueError($e, $lines),
            default => new ErrorDetail(ErrorType::Syntax, self::ERROR_CODES['syntax_error'], Severity::Error, $e->getMessage(), 1, 1, $lines[0] ?? ''),
        };
    }

    /** @param list<string> $lines */
    private static function unexpectedToken(Failure $e, array $lines): ErrorDetail
    {
        $line = $e->scriptLine;
        $token = $e->token;
        $type = $token->type ?? '';
        $value = $token->value ?? '';
        $source = $lines[$line - 1] ?? '';
        $before = $line > 1 && $line <= count($lines) + 1 ? $lines[$line - 2] : null;
        $after = $line > 0 && $line < count($lines) ? $lines[$line] : null;
        $expected = $e->expected;

        if ($type === 'CLICK' && self::mentions($expected, 'THEN')) {
            $code = self::ERROR_CODES['missing_then'];
            $message = "Missing 'THEN' keyword after IF condition";
            $suggestions = [new Suggestion("Add 'THEN' after the condition", $source !== '' ? str_replace('CLICK', 'THEN CLICK', $source) : null)];
        } elseif ($type === '$END') {
            $code = self::ERROR_CODES['missing_endproc'];
            $message = 'Unexpected end of script';
            $suggestions = [new Suggestion('Check for missing ENDPROC'), new Suggestion('Ensure all procedures are properly closed')];
        } elseif (self::mentions($expected, 'RPAR')) {
            $code = self::ERROR_CODES['missing_paren'];
            $message = "Missing closing parenthesis ')'";
            $suggestions = [new Suggestion('Add closing parenthesis at the end of the condition')];
        } elseif (self::mentions($expected, 'COMMA')) {
            $code = self::ERROR_CODES['missing_comma'];
            $message = "Missing comma ',' in command";
            $suggestions = [new Suggestion('Add comma between arguments')];
        } elseif ($type === 'NAME' && self::mentions($expected, 'BACKTICK_STRING')) {
            $code = self::ERROR_CODES['missing_backticks'];
            $message = 'Selector must be wrapped in backticks';
            $suggestions = [new Suggestion('Wrap the selector in backticks', "`{$value}`")];
        } else {
            $code = self::ERROR_CODES['syntax_error'];
            $message = "Unexpected '{$value}'";
            $names = array_slice(array_values(array_filter($expected, static fn (string $t): bool => !str_starts_with($t, '_'))), 0, 3);
            if ($names !== []) {
                $message .= '. Expected: ' . implode(', ', $names);
            }
            $suggestions = [];
        }
        return new ErrorDetail(ErrorType::Syntax, $code, Severity::Error, $message, $line, $e->scriptColumn, $source,
            lineBefore: $before, lineAfter: $after, suggestions: $suggestions);
    }

    /** @param list<string> $lines */
    private static function unexpectedChars(Failure $e, array $lines): ErrorDetail
    {
        $source = $lines[$e->scriptLine - 1] ?? '';
        $click = strpos($source, 'CLICK');
        if ($click !== false && $e->scriptColumn > mb_strlen(substr($source, 0, $click))) {
            $code = self::ERROR_CODES['missing_backticks'];
            $message = 'Selector must be wrapped in backticks';
            $suggestions = [new Suggestion('Wrap the selector in backticks', (string) preg_replace('/CLICK\s+(\S+)/u', 'CLICK `$1`', $source))];
        } else {
            $code = self::ERROR_CODES['syntax_error'];
            $message = "Invalid character at position {$e->scriptColumn}";
            $suggestions = [];
        }
        return new ErrorDetail(ErrorType::Syntax, $code, Severity::Error, $message, $e->scriptLine, $e->scriptColumn, $source, suggestions: $suggestions);
    }

    /** @param list<string> $lines */
    private static function valueError(Failure $e, array $lines): ErrorDetail
    {
        $message = $e->getMessage();
        if (str_contains($message, 'Unknown procedure') && preg_match("/'([^']+)'/", $message, $m) === 1) {
            $name = $m[1];
            foreach ($lines as $i => $line) {
                if (str_contains($line, $name) && !str_starts_with(trim($line), 'PROC')) {
                    $column = mb_strlen(substr($line, 0, (int) strpos($line, $name))) + 1;
                    return new ErrorDetail(ErrorType::Runtime, self::ERROR_CODES['undefined_proc'], Severity::Error,
                        "Undefined procedure '{$name}'", $i + 1, $column, $line,
                        suggestions: [new Suggestion('Define the procedure before using it', "PROC {$name}\n  # commands here\nENDPROC")]);
                }
            }
        }
        return new ErrorDetail(ErrorType::Runtime, 'E999', Severity::Error, $message, 1, 1, $lines[0] ?? '');
    }

    /** @param list<string> $expected Python's `'X' in str(expected)` substring test */
    private static function mentions(array $expected, string $name): bool
    {
        foreach ($expected as $t) {
            if (str_contains($t, $name)) {
                return true;
            }
        }
        return false;
    }
}
