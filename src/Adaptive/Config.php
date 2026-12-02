<?php

declare(strict_types=1);

namespace Pam\Crawl\Adaptive;

use Pam\Crawl\Llm\Client;
use Pam\Crawl\Llm\Config as LlmConfig;
use Pam\Crawl\Llm\Embeddings;

/**
 * crawl4ai AdaptiveConfig. strategy "statistical" (term statistics, no network) or
 * "embedding" (semantic coverage: LLM query expansion + embeddings).
 */
final readonly class Config
{
    public const array STRATEGIES = ['statistical', 'embedding'];

    public function __construct(
        public float $confidenceThreshold = 0.7,
        public int $maxDepth = 5,
        public int $maxPages = 20,
        public int $topKLinks = 3,
        public float $minGainThreshold = 0.1,
        public float $saturationThreshold = 0.8,
        public float $consistencyThreshold = 0.7,
        public float $coverageWeight = 0.4,
        public float $consistencyWeight = 0.3,
        public float $saturationWeight = 0.3,
        public float $relevanceWeight = 0.5,
        public float $noveltyWeight = 0.3,
        public float $authorityWeight = 0.2,
        public bool $saveState = false,
        public ?string $statePath = null,
        /** seconds per head peek during link preview */
        public float $linkPreviewTimeout = 5.0,
        /** links previewed per page (crawl4ai: 50) */
        public int $linkPreviewMaxLinks = 50,
        public int $linkPreviewConcurrency = 5,
        /**
         * When a page has more links than linkPreviewMaxLinks, pick the most promising
         * ones (anchor/query overlap + intrinsic score) instead of the first ones in
         * document order (crawl4ai behaviour).
         */
        public bool $preRankLinks = true,
        /** 'statistical' | 'embedding' */
        public string $strategy = 'statistical',
        /** embedding provider used when embeddingLlmConfig is null (crawl4ai: a local sentence-transformers model) */
        public string $embeddingModel = 'ollama/nomic-embed-text',
        /** embeddings endpoint (OpenAI-compatible, Ollama, Gemini) */
        public LlmConfig|Embeddings|null $embeddingLlmConfig = null,
        /** chat model for query expansion; defaults to openai/gpt-4o-mini (crawl4ai DEFAULT_PROVIDER) */
        public LlmConfig|Client|null $queryLlmConfig = null,
        public int $nQueryVariations = 10,
        public float $coverageThreshold = 0.85,
        public float $alphaShapeAlpha = 0.5,
        /** below this confidence the content is unrelated to the query: stop */
        public float $embeddingMinConfidenceThreshold = 0.1,
        public float $embeddingCoverageRadius = 0.2,
        public float $embeddingKExp = 1.0,
        public float $embeddingNearestWeight = 0.7,
        public float $embeddingTopKWeight = 0.3,
        /** links more similar than this to the knowledge base are penalized */
        public float $embeddingOverlapThreshold = 0.85,
        public float $embeddingMinRelativeImprovement = 0.1,
        public float $embeddingValidationMinScore = 0.3,
        public float $embeddingQualityMinConfidence = 0.7,
        public float $embeddingQualityMaxConfidence = 0.95,
        public float $embeddingQualityScaleFactor = 0.833,
        /** crawl4ai coverage_tau: score = share of query points with best similarity >= tau (null = mean similarity) */
        public ?float $coverageTau = null,
    ) {
    }

    /** @param array<string, mixed> $changes named constructor arguments to replace */
    public function with(array $changes): self
    {
        foreach (array_keys(array_diff_key($changes, get_object_vars($this))) as $unknown) {
            throw new \Error('Unknown named parameter $' . $unknown);
        }
        return self::build(self::class, array_merge(get_object_vars($this), $changes));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $args
     * @return T
     */
    private static function build(string $class, array $args): object
    {
        return new $class(...$args);
    }

    public function validate(): void
    {
        $checks = [
            'confidenceThreshold must be between 0 and 1' => $this->confidenceThreshold >= 0 && $this->confidenceThreshold <= 1,
            'maxDepth must be positive' => $this->maxDepth > 0,
            'maxPages must be positive' => $this->maxPages > 0,
            'topKLinks must be positive' => $this->topKLinks > 0,
            'minGainThreshold must be between 0 and 1' => $this->minGainThreshold >= 0 && $this->minGainThreshold <= 1,
            'coverage weights must sum to 1' => abs($this->coverageWeight + $this->consistencyWeight + $this->saturationWeight - 1.0) < 0.001,
            'link scoring weights must sum to 1' => abs($this->relevanceWeight + $this->noveltyWeight + $this->authorityWeight - 1.0) < 0.001,
            'linkPreviewMaxLinks must be positive' => $this->linkPreviewMaxLinks > 0,
            'strategy must be one of: ' . implode(', ', self::STRATEGIES) => in_array($this->strategy, self::STRATEGIES, true),
            'nQueryVariations must be positive' => $this->nQueryVariations > 0,
            'embeddingCoverageRadius must be between 0 and 1' => $this->embeddingCoverageRadius > 0 && $this->embeddingCoverageRadius < 1,
            'embeddingKExp must be positive' => $this->embeddingKExp > 0,
            'embeddingNearestWeight must be between 0 and 1' => $this->embeddingNearestWeight >= 0 && $this->embeddingNearestWeight <= 1,
            'embeddingTopKWeight must be between 0 and 1' => $this->embeddingTopKWeight >= 0 && $this->embeddingTopKWeight <= 1,
            'Embedding weights must sum to 1' => abs($this->embeddingNearestWeight + $this->embeddingTopKWeight - 1.0) < 0.001,
            'embeddingOverlapThreshold must be between 0 and 1' => $this->embeddingOverlapThreshold >= 0 && $this->embeddingOverlapThreshold <= 1,
            'embeddingMinRelativeImprovement must be between 0 and 1' => $this->embeddingMinRelativeImprovement > 0 && $this->embeddingMinRelativeImprovement < 1,
            'embeddingValidationMinScore must be between 0 and 1' => $this->embeddingValidationMinScore >= 0 && $this->embeddingValidationMinScore <= 1,
            'embeddingQualityMinConfidence must be between 0 and 1' => $this->embeddingQualityMinConfidence >= 0 && $this->embeddingQualityMinConfidence <= 1,
            'embeddingQualityMaxConfidence must be between 0 and 1' => $this->embeddingQualityMaxConfidence >= 0 && $this->embeddingQualityMaxConfidence <= 1,
            'embeddingQualityScaleFactor must be positive' => $this->embeddingQualityScaleFactor > 0,
            'embeddingMinConfidenceThreshold must be between 0 and 1' => $this->embeddingMinConfidenceThreshold >= 0 && $this->embeddingMinConfidenceThreshold <= 1,
        ];
        foreach ($checks as $message => $ok) {
            if (!$ok) {
                throw new \InvalidArgumentException($message);
            }
        }
    }
}
