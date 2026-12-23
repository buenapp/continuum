<?php

namespace Continuum\Bridge;

use Continuum\Storage\VectorCache;

/**
 * Semantic ranking via embedding cosine similarity.
 *
 * Each text is ranked by its first $maxChars characters, because one input
 * over the model's token limit fails its whole batch. The returned items
 * keep their full text.
 *
 * Item vectors come from the cache when one is given; only the query and
 * the missing items go to the endpoint. They are cached batch by batch, so
 * a ranking that runs out of time leaves less work for the next one.
 */
class EmbeddingRanker implements RankingProviderInterface {

    /** Fits models with a 2048-token limit. */
    public const DEFAULT_MAX_CHARS = 2000;

    private const BATCH_SIZE = 64;

    /** Seconds for all embedding requests of one ranking. */
    private const TIME_LIMIT = 10;

    /** @var array<string, array<int, float>> one pack ranks several lists by the same query */
    private array $queryVectors = [];

    public function __construct(
        private EmbeddingProvider $provider,
        private string $model,
        private string $apiKey = '',
        private int $maxChars = self::DEFAULT_MAX_CHARS,
        private ?VectorCache $cache = null,
    ) {}

    public function rank(array $items, string $query): array {
        if (empty($items)) { return $items; }
        $items = array_values($items);
        $texts = array_map(fn($i) => $this->shorten($i['text'] ?? ''), $items);
        $deadline = microtime(true) + self::TIME_LIMIT;

        $vectors = $this->cache?->get($texts) ?? [];
        $missing = array_values(array_diff(array_keys($texts), array_keys($vectors)));

        $query = $this->shorten($query);
        if (!isset($this->queryVectors[$query])) {
            $first = array_splice($missing, 0, self::BATCH_SIZE - 1);
            $fresh = $this->embed(array_merge([$query], $this->pick($texts, $first)), $deadline);
            $this->queryVectors[$query] = array_shift($fresh);
            $vectors = $this->store($texts, $first, $fresh) + $vectors;
        }
        $qv = $this->queryVectors[$query];

        // A different length means the model behind the same name changed.
        foreach ($vectors as $i => $v) {
            if (count($v) !== count($qv)) { $missing[] = $i; }
        }
        foreach (array_chunk($missing, self::BATCH_SIZE) as $batch) {
            $vectors = $this->store($texts, $batch, $this->embed($this->pick($texts, $batch), $deadline)) + $vectors;
        }

        $qnorm = sqrt(array_sum(array_map(fn($x) => $x * $x, $qv))) ?: 1.0;
        foreach ($items as $i => $item) {
            $dot = 0.0; $vnorm = 0.0;
            foreach ($vectors[$i] as $j => $x) { $dot += $x * ($qv[$j] ?? 0); $vnorm += $x * $x; }
            $items[$i]['_score'] = $vnorm > 0 ? $dot / (sqrt($vnorm) * $qnorm) : 0.0;
        }
        usort($items, fn($a, $b) => $b['_score'] <=> $a['_score']);
        return $items;
    }

    private function shorten(string $text): string {
        return mb_substr($text, 0, $this->maxChars, 'UTF-8');
    }

    /** @return array<int, string> */
    private function pick(array $texts, array $indexes): array {
        return array_map(fn($i) => $texts[$i], $indexes);
    }

    /** @return array<int, array<int, float>> vectors by item index */
    private function store(array $texts, array $indexes, array $vectors): array {
        foreach ($indexes as $n => $i) { $this->cache?->put($texts[$i], $vectors[$n]); }
        return array_combine($indexes, $vectors);
    }

    /** @return array<int, array<int, float>> one vector per input, in order */
    private function embed(array $inputs, float $deadline): array {
        $remaining = (int)ceil($deadline - microtime(true));
        if ($remaining < 1) {
            throw new \RuntimeException('embeddings took longer than ' . self::TIME_LIMIT . ' seconds');
        }
        $this->provider->setTimeout($remaining);
        $vectors = array_values($this->provider->embed($inputs, $this->model, $this->apiKey));
        if (count($vectors) !== count($inputs)) {
            throw new \RuntimeException('embeddings endpoint returned ' . count($vectors) . ' vectors for ' . count($inputs) . ' inputs');
        }
        return $vectors;
    }
}
