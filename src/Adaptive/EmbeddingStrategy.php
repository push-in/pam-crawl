<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config as LlmConfig;
use Pam\Crawl\Llm\Embeddings;
use Pam\Crawl\Llm\Json;
use Pam\Crawl\Llm\LlmException;
use Pam\Crawl\Llm\Value;
use Pam\Crawl\Seed\ScoredLink;

/**
 * crawl4ai EmbeddingStrategy: the query is expanded by an LLM into variations (a point
 * cloud in embedding space, 80% train / 20% held-out validation); confidence is how close
 * the knowledge base gets to every train point; links are ranked by how much their
 * text embedding closes the remaining gaps, penalized when redundant with what is known;
 * the crawl stops on irrelevance, budget, or a validated learning-curve plateau.
 *
 *   $adaptive = new AdaptiveCrawler(new Config(strategy: 'embedding',
 *       embeddingLlmConfig: new Llm\Config('ollama/nomic-embed-text'),
 *       queryLlmConfig: new Llm\Config('ollama/qwen2.5:3b')));
 */
final class EmbeddingStrategy implements Strategy
{
    /** crawl4ai _kb_similarity_threshold: new pages this similar to a known one add no embedding */
    public const float KB_SIMILARITY_THRESHOLD = 0.95;

    public readonly Embeddings $embeddings;
    public readonly Client $llm;
    /** @var list<string> held-out query variations */
    public private(set) array $validationQueries = [];
    public private(set) bool $validationPassed = false;
    /** @var list<list<float>>|null */
    private ?array $validationEmbeddings = null;
    private readonly \Random\Randomizer $random;

    public function __construct(
        private readonly Config $config = new Config(strategy: 'embedding'),
        Embeddings|LlmConfig|string|null $embeddings = null,
        Client|LlmConfig|null $queryLlm = null,
        ?\Random\Randomizer $random = null,
    ) {
        $this->embeddings = Embeddings::of($embeddings ?? $config->embeddingLlmConfig ?? $config->embeddingModel);
        $this->llm = Client::of($queryLlm ?? $config->queryLlmConfig ?? new LlmConfig('openai/gpt-4o-mini'));
        $this->random = $random ?? new \Random\Randomizer();
    }

    public function start(State $state, Config $config, bool $resumed): void
    {
        $state->embeddingModel = $this->embeddings->config->vendor . '/' . $this->embeddings->model;
        if ($resumed && $state->queryEmbeddings !== []) {
            return;
        }
        [$embeddings, $queries] = $this->mapQuerySemanticSpace($state->query, $config->nQueryVariations);
        $state->queryEmbeddings = $embeddings;
        $state->expandedQueries = array_slice($queries, 1);
    }

    /**
     * crawl4ai map_query_semantic_space: asks the LLM for 1.3 n variations, keeps the original
     * query in training, holds out max(2, 20%) shuffled variations for validation. When the
     * LLM is unreachable the original query alone is used (and noted in no metric).
     *
     * @return array{list<list<float>>, list<string>} train embeddings and train queries
     */
    public function mapQuerySemanticSpace(string $query, int $nSynthetic = 10): array
    {
        $total = (int) ($nSynthetic * 1.3);
        $prompt = "Generate {$total} variations of this query that explore different aspects: '{$query}'\n        \n"
            . "        These should be queries a user might ask when looking for similar information.\n"
            . "        Include different phrasings, related concepts, and specific aspects.\n        \n"
            . '        Return a JSON object of the form {"queries": ["...", "..."]}.';
        try {
            $data = Json::decode($this->llm->chat($prompt, ['json' => true])->text);
            $variations = Value::strings(is_array($data) ? ($data['queries'] ?? []) : []);
        } catch (LlmException) {
            $variations = [];
        }
        $variations = array_values(array_filter(array_map(trim(...), $variations), static fn (string $q): bool => $q !== ''));
        $variations = $this->random->shuffleArray($variations);
        $nValidation = max(2, (int) (count($variations) * 0.2));
        $this->validationQueries = array_slice($variations, -$nValidation);
        $this->validationEmbeddings = null;
        $train = [$query, ...array_slice($variations, 0, max(0, count($variations) - $nValidation))];
        return [$this->embeddings->embedMany($train), $train];
    }

    /** crawl4ai calculate_confidence: mean over query points of the best cosine to any document (or hit rate >= coverageTau). */
    public function confidence(State $state, Config $config = new Config()): float
    {
        if ($state->kbEmbeddings === [] || $state->queryEmbeddings === []) {
            return 0.0;
        }
        $kb = array_map(Embeddings::normalize(...), $state->kbEmbeddings);
        $best = [];
        foreach ($state->queryEmbeddings as $q) {
            $q = Embeddings::normalize($q);
            $max = -INF;
            foreach ($kb as $d) {
                $max = max($max, Embeddings::dot($q, $d));
            }
            $best[] = $max;
        }
        $tau = $this->config->coverageTau;
        $mean = array_sum($best) / count($best);
        $score = $tau !== null ? count(array_filter($best, static fn (float $b): bool => $b >= $tau)) / count($best) : $mean;
        sort($best);
        $mid = intdiv(count($best), 2);
        $state->metrics['coverage_score'] = $score;
        $state->metrics['avg_best_similarity'] = $mean;
        $state->metrics['median_best_similarity'] = count($best) % 2 === 1 ? $best[$mid] : ($best[$mid - 1] + $best[$mid]) / 2;
        return $score;
    }

    /**
     * crawl4ai find_coverage_gaps: cosine distance from each query point to its nearest document (1.0 with no documents).
     *
     * @return list<float>
     */
    public function coverageGaps(State $state): array
    {
        if ($state->kbEmbeddings === []) {
            return array_fill(0, count($state->queryEmbeddings), 1.0);
        }
        $kb = array_map(Embeddings::normalize(...), $state->kbEmbeddings);
        $gaps = [];
        foreach ($state->queryEmbeddings as $q) {
            $q = Embeddings::normalize($q);
            $min = INF;
            foreach ($kb as $d) {
                $min = min($min, 1.0 - Embeddings::dot($q, $d));
            }
            $gaps[] = $min;
        }
        return $gaps;
    }

    public function rankLinks(State $state, Config $config = new Config()): array
    {
        $links = [];
        foreach ($state->pendingLinks as $link) {
            if (!$state->attempted($link->url)) {
                $links[$link->url] ??= $link;
            }
        }
        if ($links === []) {
            return [];
        }
        $gaps = $this->coverageGaps($state);
        $state->semanticGaps = $gaps;
        return $this->selectLinksForExpansion(array_values($links), $gaps, $state);
    }

    /**
     * crawl4ai select_links_for_expansion: average (doubled) distance reduction over the gaps
     * still outside the coverage radius, times an overlap penalty, blended 80/20 with the
     * link's contextual (head BM25) score.
     *
     * @param list<ScoredLink> $candidates
     * @param list<float> $gaps
     * @return list<array{ScoredLink, float}>
     */
    public function selectLinksForExpansion(array $candidates, array $gaps, State $state): array
    {
        $texts = [];
        foreach ($candidates as $i => $link) {
            $text = trim(implode(' ', array_filter([$link->link->text, $link->link->title, $link->head->meta['description'] ?? ''], static fn (string $p): bool => $p !== '')));
            if ($text !== '') {
                $texts[$i] = $text;
            }
        }
        if ($texts === []) {
            return [];
        }
        $vectors = array_combine(array_keys($texts), $this->embeddings->embedMany(array_values($texts)));
        $radius = $this->config->embeddingCoverageRadius;
        $queries = array_map(Embeddings::normalize(...), $state->queryEmbeddings);
        $kb = array_map(Embeddings::normalize(...), $state->kbEmbeddings);
        $needing = count(array_filter($gaps, static fn (float $g): bool => $g > $radius));
        $scored = [];
        foreach ($vectors as $i => $vector) {
            $link = $candidates[$i];
            $unit = Embeddings::normalize($vector);
            if ($gaps === []) {
                $scored[] = [$link, 0.0];
                continue;
            }
            $improvement = 0.0;
            foreach ($gaps as $g => $gap) {
                if ($gap > $radius) {
                    $distance = 1.0 - Embeddings::dot($unit, $queries[$g]);
                    if ($distance < $gap) {
                        $improvement += ($gap - $distance) * 2;
                    }
                }
            }
            $score = $needing > 0 ? $improvement / $needing : 0.0;
            if ($kb !== []) {
                $max = max(array_map(static fn (array $d): float => Embeddings::dot($d, $unit), $kb));
                $threshold = $this->config->embeddingOverlapThreshold;
                $score *= 1 - ($max > $threshold ? ($max - $threshold) * 2 : 0.0);
            }
            if ($link->contextualScore !== null && $link->contextualScore != 0.0) {
                $score = $score * 0.8 + $link->contextualScore * 0.2;
            }
            $scored[] = [$link, $score];
        }
        usort($scored, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
        return $scored;
    }

    /** crawl4ai validate_coverage: mean of (1 - nearest distance) for the held-out variations. */
    public function validateCoverage(State $state): float
    {
        if ($this->validationQueries === []) {
            return (float) ($state->metrics['confidence'] ?? 0.0);
        }
        $this->validationEmbeddings ??= $this->embeddings->embedMany($this->validationQueries);
        if ($state->kbEmbeddings === []) {
            return 0.0;
        }
        $kb = array_map(Embeddings::normalize(...), $state->kbEmbeddings);
        $sum = 0.0;
        foreach ($this->validationEmbeddings as $v) {
            $v = Embeddings::normalize($v);
            $min = INF;
            foreach ($kb as $d) {
                $min = min($min, 1.0 - Embeddings::dot($v, $d));
            }
            $sum += 1.0 - $min;
        }
        $score = $sum / count($this->validationEmbeddings);
        $state->metrics['validation_confidence'] = $score;
        return $score;
    }

    /** crawl4ai should_stop: irrelevance, budget, or a converged learning curve that passes validation. */
    public function shouldStop(State $state, Config $config = new Config()): bool
    {
        $confidence = (float) ($state->metrics['confidence'] ?? 0.0);
        if ($confidence < $config->embeddingMinConfidenceThreshold && $state->crawledUrls !== []) {
            $state->metrics['stopped_reason'] = 'below_minimum_relevance_threshold';
            $state->metrics['is_irrelevant'] = true;
            return true;
        }
        if (count($state->crawledUrls) >= $config->maxPages || $state->pendingLinks === []) {
            return true;
        }
        $state->confidenceHistory[] = $confidence;
        $history = $state->confidenceHistory;
        if (count($history) < 2) {
            return false;
        }
        $diffs = 0.0;
        for ($i = 1, $n = count($history); $i < $n; ++$i) {
            $diffs += abs($history[$i] - $history[$i - 1]);
        }
        $avg = $diffs / (count($history) - 1);
        $state->metrics['avg_improvement'] = $avg;
        if ($avg < $this->config->embeddingMinRelativeImprovement * $confidence) {
            if ($this->validateCoverage($state) > $this->config->embeddingValidationMinScore) {
                $state->metrics['stopped_reason'] = 'converged_validated';
                $this->validationPassed = true;
                return true;
            }
            $state->metrics['stopped_reason'] = 'low_validation';
        }
        return false;
    }

    /** crawl4ai get_quality_confidence: validated runs map learning 0.4..0.7 onto the quality band, others get 0.8 x learning. */
    public function qualityConfidence(State $state): float
    {
        $learning = (float) ($state->metrics['learning_score'] ?? 0.0);
        $validation = (float) ($state->metrics['validation_confidence'] ?? 0.0);
        $c = $this->config;
        if ($this->validationPassed && $validation > $c->embeddingValidationMinScore) {
            return match (true) {
                $learning < 0.4 => $c->embeddingQualityMinConfidence,
                $learning > 0.7 => $c->embeddingQualityMaxConfidence,
                default => $c->embeddingQualityMinConfidence + ($learning - 0.4) * $c->embeddingQualityScaleFactor,
            };
        }
        return $learning * 0.8;
    }

    public function finish(State $state, Config $config): float
    {
        // crawl4ai computes this learning score but never stores it, so its quality mapping always saw 0
        $state->metrics['learning_score'] = $this->confidence($state, $config);
        return $this->qualityConfidence($state);
    }

    /** crawl4ai update_state: embeds new pages (first 5000 chars) and adds those not near-duplicates of the knowledge base. */
    public function update(State $state, array $documents): void
    {
        $docs = array_values(array_filter($documents, static fn (Document $d): bool => $d->content !== ''));
        if ($docs === []) {
            return;
        }
        $vectors = $this->embeddings->embedMany(array_map(static fn (Document $d): string => mb_substr($d->content, 0, 5000), $docs));
        $kb = array_map(Embeddings::normalize(...), $state->kbEmbeddings);
        $added = [];
        foreach ($vectors as $i => $vector) {
            if ($kb !== []) {
                $unit = Embeddings::normalize($vector);
                $max = max(array_map(static fn (array $d): float => Embeddings::dot($d, $unit), $kb));
                if ($max >= self::KB_SIMILARITY_THRESHOLD) {
                    continue;
                }
            }
            $added[] = $vector;
            $state->crawlOrder[] = $docs[$i]->url;
        }
        foreach ($added as $vector) {
            $state->kbEmbeddings[] = $vector;
        }
        $state->totalDocuments += count($docs);
    }
}
