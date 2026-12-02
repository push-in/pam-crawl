<?php

declare(strict_types=1);

namespace Pam\Crawl\Llm;

use Pam\Crawl\Chunk\FixedLengthWord;
use Pam\Crawl\Chunk\Words;
use Pam\Crawl\Page;
use Pam\Crawl\Text\Bm25;
use Pam\Crawl\Text\Tokenizer;

/**
 * Question answering over a page: the Markdown is cut into passages, the BM25 top-K
 * passages (kept in document order) are numbered and sent as context, and the LLM
 * answers citing them as ⟨n⟩.
 *
 *   $answer = new Ask(new Config('anthropic'))->ask($page, 'What is the refund window?');
 *   echo $answer->text;               // "Refunds are accepted within 30 days ⟨2⟩."
 *   $answer->citations;               // [['n' => 2, 'text' => '...']]
 */
final class Ask
{
    public const string SYSTEM = "You answer questions using only the numbered context passages taken from a web page.\n"
        . "Cite every claim with the number of the passage that supports it, written as ⟨n⟩ (for example ⟨1⟩ or ⟨2⟩⟨4⟩), right after the claim.\n"
        . "If the passages do not contain the answer, say that the page does not say. Be concise and answer in the language of the question.";

    public private(set) TokenUsage $usage;
    private readonly Client $client;

    /** @param array<string, mixed> $options extra Client::chat options */
    public function __construct(
        Client|Config $llm,
        public readonly int $topK = 6,
        public readonly int $passageWords = 150,
        public readonly string $system = self::SYSTEM,
        private readonly array $options = [],
    ) {
        $this->client = Client::of($llm);
        $this->usage = new TokenUsage();
    }

    /** @param Page|string $source a page or Markdown/plain text */
    public function ask(Page|string $source, string $question): Answer
    {
        $url = $source instanceof Page ? $source->url : '';
        $context = $this->context($source instanceof Page ? $source->content->raw : $source, $question);
        $completion = $this->client->chat([
            ['role' => 'system', 'content' => $this->system],
            ['role' => 'user', 'content' => $this->prompt($context, $question, $url)],
        ], $this->options);
        $this->usage = $this->usage->plus($completion->usage);
        return new Answer($completion->text, self::citations($completion->text, $context), $context, $completion->usage, $url);
    }

    /**
     * Top-K passages for the question, in document order.
     * @return list<string>
     */
    public function context(string $markdown, string $question): array
    {
        $passages = $this->passages($markdown);
        if (count($passages) <= $this->topK) {
            return $passages;
        }
        $scores = (new Bm25(array_map(static fn ($p) => Tokenizer::tokens($p), $passages)))->scores(Tokenizer::tokens($question));
        arsort($scores);
        $keep = array_slice(array_keys($scores), 0, max(1, $this->topK), true);
        sort($keep);
        return array_map(static fn (int $i) => $passages[$i], $keep);
    }

    /** @param list<string> $context */
    public function prompt(array $context, string $question, string $url = ''): string
    {
        $lines = [];
        foreach ($context as $i => $passage) {
            $lines[] = '⟨' . ($i + 1) . '⟩ ' . $passage;
        }
        return ($url !== '' ? "Page: $url\n\n" : '') . "Context passages:\n\n" . implode("\n\n", $lines) . "\n\nQuestion: $question";
    }

    /**
     * @param list<string> $context
     * @return list<array{n: int, text: string}>
     */
    public static function citations(string $answer, array $context): array
    {
        preg_match_all('/[⟨〈<\[](\d{1,3})[⟩〉>\]]/u', $answer, $m);
        $seen = [];
        $out = [];
        foreach ($m[1] as $n) {
            $n = (int) $n;
            if ($n >= 1 && isset($context[$n - 1]) && !isset($seen[$n])) {
                $seen[$n] = true;
                $out[] = ['n' => $n, 'text' => $context[$n - 1]];
            }
        }
        return $out;
    }

    /**
     * Paragraph-aligned passages of about `passageWords` words.
     * @return list<string>
     */
    private function passages(string $markdown): array
    {
        $out = [];
        $buffer = [];
        $words = 0;
        $splitter = new FixedLengthWord(max(20, $this->passageWords));
        // link targets and images are noise for retrieval and waste prompt tokens
        $markdown = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $markdown) ?? $markdown;
        $markdown = preg_replace('/\[([^\]]*)\]\((?:[^()\s]|\([^)]*\))+(?:\s+"[^"]*")?\)/u', '$1', $markdown) ?? $markdown;
        foreach (preg_split('/\n\s*\n/u', $markdown) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            $count = count(Words::of($paragraph));
            if ($count > $this->passageWords * 2) {
                if ($buffer !== []) {
                    $out[] = implode("\n\n", $buffer);
                    $buffer = [];
                    $words = 0;
                }
                array_push($out, ...$splitter->chunk($paragraph));
                continue;
            }
            $buffer[] = $paragraph;
            $words += $count;
            if ($words >= $this->passageWords) {
                $out[] = implode("\n\n", $buffer);
                $buffer = [];
                $words = 0;
            }
        }
        if ($buffer !== []) {
            $out[] = implode("\n\n", $buffer);
        }
        return $out;
    }
}
