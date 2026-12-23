<?php

namespace Continuum\Tests;

use PHPUnit\Framework\TestCase;
use Continuum\Storage\ValKeyStore;
use Continuum\Storage\CouchDBStore;
use Continuum\Storage\ArcadeDBStore;
use Continuum\Storage\ContinuumStorage;

class ContinuumStorageTest extends TestCase {

    private function facade(FakeCouch $couch, FakeArcade $arcade): ContinuumStorage {
        return new ContinuumStorage(new ValKeyStore(new FakeRespClient([])), $couch, $arcade);
    }

    public function testSaveTaskWritesDurableAndGraph(): void {
        $couch = new FakeCouch([['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '1-a']]]);
        $arcade = new FakeArcade();
        $this->facade($couch, $arcade)->saveTask('T-1', ['status' => 'open', 'title' => 'demo']);
        $this->assertCount(1, $couch->calls);
        $this->assertSame('continuum_tasks/T-1', $couch->calls[0]['path']);
        $this->assertCount(1, $arcade->calls);
        $this->assertStringContainsString('UPDATE Task', $arcade->calls[0]['body']['command']);
    }

    public function testCreateTaskLinksDependencies(): void {
        $couch = new FakeCouch([['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '1-a']]]);
        $arcade = new FakeArcade();
        $wrote = $this->facade($couch, $arcade)->createTask('T-1', ['title' => 'demo', 'scope' => 'PrOj'], ['T-A', 'T-B']);
        $this->assertSame('1-a', $wrote['rev']);
        $this->assertSame('proj', $couch->calls[0]['data']['scope']);
        $this->assertSame(['T-A', 'T-B'], array_column(array_column(array_column($arcade->calls, 'body'), 'params'), 'parent'));
    }

    public function testCreateTaskRemovesDocumentWhenVertexFails(): void {
        $couch = new FakeCouch([
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '1-a']],
            ['code' => 200, 'body' => ['ok' => true]],
        ]);
        $arcade = new FakeArcade([['code' => 503, 'body' => ['detail' => 'conflict detail']]]);
        try {
            $this->facade($couch, $arcade)->createTask('T-1', ['title' => 'demo']);
            $this->fail('expected the graph failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('conflict detail', $e->getMessage());
        }
        $this->assertSame('DELETE', $couch->calls[1]['verb']);
        $this->assertSame('continuum_tasks/T-1?rev=1-a', $couch->calls[1]['path']);
    }

    public function testCreateTaskRemovesVertexAndDocumentWhenLinkFails(): void {
        $couch = new FakeCouch([
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '1-a']],
            ['code' => 200, 'body' => ['ok' => true]],
        ]);
        $arcade = new FakeArcade([['result' => []], ['code' => 503, 'body' => ['detail' => 'conflict detail']]]);
        try {
            $this->facade($couch, $arcade)->createTask('T-1', ['title' => 'demo'], ['T-A']);
            $this->fail('expected the graph failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CREATE EDGE DEPENDS_ON', $e->getMessage());
        }
        $this->assertStringContainsString('DELETE FROM Task', $arcade->calls[2]['body']['command']);
        $this->assertSame('DELETE', $couch->calls[1]['verb']);
    }

    public function testCreateTaskReportsDocumentItCouldNotRemove(): void {
        $couch = new FakeCouch([
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '1-a']],
            ['code' => 500, 'body' => []],
        ]);
        $arcade = new FakeArcade([['code' => 503, 'body' => ['detail' => 'conflict detail']]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^task T-1 was stored without its graph entry.*conflict detail/');
        $this->facade($couch, $arcade)->createTask('T-1', ['title' => 'demo']);
    }

    public function testCreateTaskLeavesExistingTaskAloneOnIdCollision(): void {
        $couch = new FakeCouch([['code' => 409, 'body' => ['error' => 'conflict']]]);
        $arcade = new FakeArcade();
        try {
            $this->facade($couch, $arcade)->createTask('T-1', ['title' => 'demo']);
            $this->fail('expected the revision conflict');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('revision conflict', $e->getMessage());
        }
        $this->assertCount(1, $couch->calls);
        $this->assertCount(0, $arcade->calls);
    }

    public function testScopeNormalizationKeepsOtherIdentifiersExact(): void {
        $resp = new FakeRespClient([]);
        $couch = new FakeCouch([
            ['code' => 201, 'body' => ['id' => 'T-MixedID', 'rev' => '1-a']],
            ['code' => 201, 'body' => ['id' => 'heliofane/CaseKey', 'rev' => '1-a']],
        ]);
        $storage = new ContinuumStorage(new ValKeyStore($resp), $couch, new FakeArcade());
        $storage->saveTask('T-MixedID', ['title' => 'demo', 'scope' => 'HELIOFANE', 'session' => 'SessionMixed']);
        $storage->enqueueTask('Heliofane', 'T-MixedID', []);
        $storage->saveBoardEntry('HELIOFANE', 'CaseKey', ['value' => true]);

        $this->assertSame('continuum_tasks/T-MixedID', $couch->calls[0]['path']);
        $this->assertSame('heliofane', $couch->calls[0]['data']['scope']);
        $this->assertSame('SessionMixed', $couch->calls[0]['data']['session']);
        $this->assertContains('continuum:queue:heliofane', array_map(fn($call) => $call[1] ?? '', $resp->calls));
        $this->assertSame('continuum_boards/heliofane%2FCaseKey', $couch->calls[1]['path']);
    }

    public function testListBoardKeysScoped(): void {
        $couch = new FakeCouch([['code' => 200, 'body' => [
            'rows' => [(object)['id' => 'main/a'], (object)['id' => 'main/b'], (object)['id' => 'other/c']],
        ]]]);
        $storage = $this->facade($couch, new FakeArcade());
        $this->assertSame(['a', 'b'], $storage->listBoardKeys('main'));
    }
}
