<?php

namespace Continuum\Tests;

use PHPUnit\Framework\TestCase;
use Continuum\Bridge\EmbeddingProvider;
use Continuum\Bridge\EmbeddingRanker;
use Continuum\Storage\RespClient;
use Continuum\Storage\VectorCache;

/** In-memory MGET/SET; $down makes every command fail. */
class MemoryRespClient extends RespClient {
    /** @var array<string, string> */ public array $data = [];
    /** @var array<int, int> */ public array $ttls = [];
    public int $calls = 0;
    public bool $down = false;
    public function __construct() {}
    public function command(string ...$args): mixed {
        $this->calls++;
        if ($this->down) { throw new \RuntimeException('RESP connect failed'); }
        if ($args[0] === 'MGET') { return array_map(fn($k) => $this->data[$k] ?? null, array_slice($args, 1)); }
        [, $key, $value, , $ttl] = $args;
        $this->data[$key] = $value;
        $this->ttls[] = (int)$ttl;
        return 'OK';
    }
}

/** Records each request; texts containing "auth" match the query "auth". */
class RecordingProvider extends EmbeddingProvider {
    /** @var array<int, array<int, string>> */ public array $requests = [];
    public int $failFrom = PHP_INT_MAX;
    public int $drop = 0;
    public function __construct(private int $dimensions = 2) {}
    public function embed(array $inputs, string $model, string $apiKey = ''): array {
        $this->requests[] = $inputs;
        if (count($this->requests) >= $this->failFrom) { throw new \RuntimeException('endpoint down'); }
        $vectors = array_map(
            fn($t) => array_pad(str_contains($t, 'auth') ? [1.0, 0.0] : [0.25, 1.0], $this->dimensions, 0.0),
            $inputs
        );
        return array_slice($vectors, 0, count($vectors) - $this->drop);
    }
}

class VectorCacheTest extends TestCase {

    private function ranker(EmbeddingProvider $provider, RespClient $client, string $model = 'm', int $maxChars = 2000): EmbeddingRanker {
        return new EmbeddingRanker($provider, $model, '', $maxChars, new VectorCache($client, 'http://e', $model));
    }

    private function items(int $count): array {
        return array_map(fn($i) => ['text' => "entry {$i}"], range(1, $count));
    }

    /** Runs $body and returns what it wrote to the PHP error log. */
    private function captureLog(callable $body): string {
        $log = tempnam(sys_get_temp_dir(), 'continuum-vec');
        $previous = ini_set('error_log', $log);
        try {
            $body();
            return (string)file_get_contents($log);
        } finally {
            ini_set('error_log', (string)$previous);
            unlink($log);
        }
    }

    public function testVectorsRoundTripByIndexAndExpire(): void {
        $client = new MemoryRespClient();
        $cache = new VectorCache($client, 'http://e', 'm');
        $cache->put('b', [0.5, -1.25, 3.0]);
        $this->assertSame([1 => [0.5, -1.25, 3.0]], $cache->get(['a', 'b']));
        $this->assertGreaterThanOrEqual(432000, $client->ttls[0]);
        $this->assertLessThanOrEqual(604800, $client->ttls[0]);
    }

    public function testEndpointAndModelSeparateVectors(): void {
        $client = new MemoryRespClient();
        (new VectorCache($client, 'http://e', 'm'))->put('a', [1.0]);
        $this->assertSame([], (new VectorCache($client, 'http://e', 'other'))->get(['a']));
        $this->assertSame([], (new VectorCache($client, 'http://other', 'm'))->get(['a']));
    }

    public function testMalformedValueIsAMiss(): void {
        $client = new MemoryRespClient();
        $cache = new VectorCache($client, 'http://e', 'm');
        $cache->put('a', [1.0]);
        $client->data = array_map(fn() => 'abc', $client->data);
        $this->assertSame([], $cache->get(['a']));
    }

    public function testSecondRankingSendsOnlyQueryAndChangedEntries(): void {
        $client = new MemoryRespClient();
        $first = new RecordingProvider();
        $items = [['text' => 'css'], ['text' => 'auth flow'], ['text' => 'docs']];
        $cold = $this->ranker($first, $client)->rank($items, 'auth');

        $second = new RecordingProvider();
        $this->assertSame($cold, $this->ranker($second, $client)->rank($items, 'auth'));
        $this->assertSame([['auth']], $second->requests);

        $items[2]['text'] = 'auth docs';
        $third = new RecordingProvider();
        $ranked = $this->ranker($third, $client)->rank($items, 'auth');
        $this->assertSame([['auth', 'auth docs']], $third->requests);
        $this->assertSame('css', $ranked[2]['text']);
    }

    public function testQueryIsSentOnceForSeveralLists(): void {
        $provider = new RecordingProvider();
        $ranker = $this->ranker($provider, new MemoryRespClient());
        $ranker->rank([['text' => 'css']], 'auth');
        $ranked = $ranker->rank([['text' => 'docs'], ['text' => 'auth flow']], 'auth');
        $ranker->rank([['text' => 'docs']], 'auth');
        $this->assertSame('auth flow', $ranked[0]['text']);
        $this->assertSame([['auth', 'css'], ['docs', 'auth flow']], $provider->requests);
    }

    public function testShortenedTextIsTheCacheIdentity(): void {
        $client = new MemoryRespClient();
        $this->ranker(new RecordingProvider(), $client, 'm', 4)->rank([['text' => 'auth one']], 'q');
        $same = new RecordingProvider();
        $this->ranker($same, $client, 'm', 4)->rank([['text' => 'auth two']], 'q');
        $this->assertSame([['q']], $same->requests);
        $longer = new RecordingProvider();
        $this->ranker($longer, $client, 'm', 8)->rank([['text' => 'auth one']], 'q');
        $this->assertSame([['q', 'auth one']], $longer->requests);
    }

    public function testInterruptedRankingContinuesFromCachedBatches(): void {
        $client = new MemoryRespClient();
        $provider = new RecordingProvider();
        $provider->failFrom = 3;
        try {
            $this->ranker($provider, $client)->rank($this->items(150), 'auth');
            $this->fail('expected the third request to fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('endpoint down', $e->getMessage());
        }
        $this->assertCount(127, $client->data);

        $next = new RecordingProvider();
        $this->assertCount(150, $this->ranker($next, $client)->rank($this->items(150), 'auth'));
        $this->assertSame([24], array_map('count', $next->requests));
    }

    public function testBatchesKeepVectorsAlignedWithItems(): void {
        $items = $this->items(150);
        $items[140]['text'] = 'auth last';
        $ranked = $this->ranker(new RecordingProvider(), new MemoryRespClient())->rank($items, 'auth');
        $this->assertSame('auth last', $ranked[0]['text']);
        $this->assertCount(150, $ranked);
    }

    public function testVectorsOfAnotherLengthAreRecomputed(): void {
        $client = new MemoryRespClient();
        $this->ranker(new RecordingProvider(2), $client)->rank([['text' => 'css'], ['text' => 'auth flow']], 'auth');
        $provider = new RecordingProvider(3);
        $ranked = $this->ranker($provider, $client)->rank([['text' => 'css'], ['text' => 'auth flow']], 'auth');
        $this->assertSame('auth flow', $ranked[0]['text']);
        $this->assertSame([['auth'], ['css', 'auth flow']], $provider->requests);
        $this->assertSame([12, 12], array_values(array_map('strlen', $client->data)));
    }

    public function testRankingWorksWhenEngineIsDown(): void {
        $client = new MemoryRespClient();
        $client->down = true;
        $ranked = [];
        $log = $this->captureLog(function () use ($client, &$ranked) {
            $ranked = $this->ranker(new RecordingProvider(), $client)->rank([['text' => 'css'], ['text' => 'auth flow']], 'auth');
        });
        $this->assertSame('auth flow', $ranked[0]['text']);
        $this->assertSame(1, $client->calls);
        $this->assertSame(1, substr_count($log, 'vector cache unavailable'));
    }

    public function testShortReplyIsRejectedAndNotCached(): void {
        $client = new MemoryRespClient();
        $provider = new RecordingProvider();
        $provider->drop = 1;
        try {
            $this->ranker($provider, $client)->rank([['text' => 'css'], ['text' => 'auth flow']], 'auth');
            $this->fail('expected the short reply to be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('2 vectors for 3 inputs', $e->getMessage());
        }
        $this->assertSame([], $client->data);
    }
}
