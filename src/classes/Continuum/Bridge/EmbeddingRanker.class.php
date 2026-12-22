<?php

namespace Continuum\Bridge;

/**
 * Semantic ranking via embedding cosine similarity.
 *
 * The query and all items go to the endpoint as one batch, and one input
 * over the model's token limit fails the whole batch. Each text is
 * therefore ranked by its first $maxChars characters; the returned items
 * keep their full text.
 */
class EmbeddingRanker implements RankingProviderInterface {

    /** Fits models with a 2048-token limit. */
    public const DEFAULT_MAX_CHARS = 2000;

    public function __construct(
        private EmbeddingProvider $provider,
        private string $model,
        private string $apiKey = '',
        private int $maxChars = self::DEFAULT_MAX_CHARS,
    ) {}

    public function rank(array $items, string $query): array {
        if (empty($items)) { return $items; }
        $inputs = array_map(
            fn($text) => mb_substr($text, 0, $this->maxChars, 'UTF-8'),
            array_merge([$query], array_map(fn($i) => $i['text'] ?? '', $items))
        );
        $vectors = $this->provider->embed($inputs, $this->model, $this->apiKey);
        $qv = array_shift($vectors);
        $qnorm = sqrt(array_sum(array_map(fn($x) => $x * $x, $qv))) ?: 1.0;
        foreach ($items as $i => $item) {
            $v = $vectors[$i] ?? [];
            $dot = 0.0; $vnorm = 0.0;
            foreach ($v as $j => $x) { $dot += $x * ($qv[$j] ?? 0); $vnorm += $x * $x; }
            $items[$i]['_score'] = $vnorm > 0 ? $dot / (sqrt($vnorm) * $qnorm) : 0.0;
        }
        usort($items, fn($a, $b) => $b['_score'] <=> $a['_score']);
        return $items;
    }
}
