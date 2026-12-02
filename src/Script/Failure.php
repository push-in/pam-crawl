<?php

declare(strict_types=1);

namespace Pam\Crawl\Script;

/**
 * Internal compile failure, mirroring the exceptions crawl4ai classifies:
 * Lark UnexpectedToken ("token"), UnexpectedCharacters ("chars"), ValueError
 * ("value") and anything else ("other").
 *
 * @internal
 */
final class Failure extends \RuntimeException
{
    /** @param list<string> $expected terminal names the parser could accept */
    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly int $scriptLine = 0,
        public readonly int $scriptColumn = 0,
        public readonly ?Token $token = null,
        public readonly array $expected = [],
    ) {
        parent::__construct($message);
    }

    /** @param list<string> $expected */
    public static function token(Token $token, array $expected): self
    {
        return new self('token', "Unexpected token {$token->type} ('{$token->value}')", $token->line, $token->column, $token, $expected);
    }

    public static function chars(int $line, int $column, string $char): self
    {
        return new self('chars', "No terminal matches '{$char}' at line {$line} col {$column}", $line, $column);
    }

    public static function value(string $message): self
    {
        return new self('value', $message);
    }

    public static function other(string $message): self
    {
        return new self('other', $message);
    }
}
