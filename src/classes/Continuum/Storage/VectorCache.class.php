<?php

namespace Continuum\Storage;

/**
 * Embedding vectors in ValKey, keyed by a hash of endpoint, model and text.
 *
 * Key schema: continuum:vec:{sha256} STR, little-endian float32 values.
 * Changed text gets a new key; unused keys expire. Expiry is not extended
 * on use, so vectors are recomputed at least once per MAX_TTL.
 *
 * The cache is optional: after an engine error it logs once and acts as
 * empty for the rest of the request.
 */
class VectorCache {

    private const PREFIX = 'continuum:vec:';

    /** Expiry is spread between these so entries do not all expire together. */
    private const MIN_TTL = 432000;
    private const MAX_TTL = 604800;

    private bool $available = true;

    public function __construct(
        private RespClient $client,
        private string $endpoint,
        private string $model,
    ) {}

    /**
     * @param array<int, string> $texts
     * @return array<int, array<int, float>> cached vectors by index of $texts; misses are absent
     */
    public function get(array $texts): array {
        if (!$this->available || empty($texts)) { return []; }
        try {
            $values = $this->client->command('MGET', ...array_map(fn($t) => $this->key($t), array_values($texts)));
        } catch (\RuntimeException $e) {
            $this->disable($e);
            return [];
        }
        $vectors = [];
        foreach (array_keys($texts) as $n => $index) {
            $value = $values[$n] ?? null;
            if (is_string($value) && $value !== '' && strlen($value) % 4 === 0) {
                $vectors[$index] = array_values(unpack('g*', $value));
            }
        }
        return $vectors;
    }

    /** @param array<int, float> $vector */
    public function put(string $text, array $vector): void {
        if (!$this->available || empty($vector)) { return; }
        try {
            $this->client->command('SET', $this->key($text), pack('g*', ...$vector),
                'EX', (string)random_int(self::MIN_TTL, self::MAX_TTL));
        } catch (\RuntimeException $e) {
            $this->disable($e);
        }
    }

    private function key(string $text): string {
        return self::PREFIX . hash('sha256', $this->endpoint . "\0" . $this->model . "\0" . $text);
    }

    private function disable(\RuntimeException $e): void {
        $this->available = false;
        error_log('Continuum: vector cache unavailable, ranking without it: ' . $e->getMessage());
    }
}
