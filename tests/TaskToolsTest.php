<?php

namespace Continuum\Tests;

use PHPUnit\Framework\TestCase;
use EnchiladaMCP\ToolRegistry;
use EnchiladaMCP\ElicitationRequired;
use Continuum\TaskTools;
use Continuum\Storage\ValKeyStore;
use Continuum\Storage\ContinuumStorage;

class TaskToolsTest extends TestCase {

    protected function setUp(): void {
        \Continuum\SessionContext::set(null);
        \Continuum\SessionContext::setDeclared(null);
        \Continuum\SessionContext::setDeclaredCert(null);
    }

    protected function tearDown(): void {
        \Continuum\SessionContext::set(null);
        \Continuum\SessionContext::setDeclared(null);
        \Continuum\SessionContext::setDeclaredCert(null);
    }

    private function storage(FakeCouch $couch, ?FakeRespClient $resp = null, ?FakeArcade $arcade = null): ContinuumStorage {
        return new ContinuumStorage(
            new ValKeyStore($resp ?? new FakeRespClient([])),
            $couch,
            $arcade ?? new FakeArcade()
        );
    }

    public function testRegistersAllTools(): void {
        $registry = new ToolRegistry();
        $registry->register(new TaskTools($this->storage(new FakeCouch([]))));
        foreach (['task_create', 'task_list', 'task_claim', 'task_update_status', 'task_handoff'] as $tool) {
            $this->assertTrue($registry->hasTool($tool), "missing tool {$tool}");
        }
        // every task tool advertises its structured-output schema
        $defs = array_column($registry->listTools(), null, 'name');
        foreach (['task_create', 'task_list', 'task_claim', 'task_update_status', 'task_handoff'] as $tool) {
            $this->assertNotEmpty($defs[$tool]['outputSchema'] ?? null, "missing outputSchema on {$tool}");
        }
    }

    public function testListReturnsDualFormatWithPhorgeId(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['rows' => [
                (object)['id' => 'T-1', 'doc' => (object)['title' => 'Real BPE tokenizer', 'scope' => 'PrOj', 'status' => 'pending', 'priority' => 2, 'phorge_task_id' => 'T123', 'updated_at' => '2026-09-13T02:00:00Z']],
            ]]],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_list('PROJ');
        $data = $result->getStructuredContent();
        $this->assertSame(1, $data['count']);
        $this->assertSame('T123', $data['tasks'][0]['phorge_task_id']);
        // text block: title leads, ids trail, Phorge id surfaced
        $text = $result->toArray()['content'][0]['text'];
        $this->assertStringContainsString('# Tasks (1 of 1) — scope=proj', $text);
        $this->assertStringContainsString('- Real BPE tokenizer [pending, p2] (T-1 · Phorge T123)', $text);
    }

    public function testCreateWritesAllThreeEnginesAndLogs(): void {
        $resp = new FakeRespClient([]);
        $arcade = new FakeArcade();
        $couch = new FakeCouch([
            ['code' => 201, 'body' => ['id' => 'x', 'rev' => '1-a']],               // PUT task doc
            ['code' => 200, 'body' => ['uuids' => ['ev1']]],                        // _uuids (event)
            ['code' => 201, 'body' => ['id' => 'ev1', 'rev' => '1-b']],             // PUT event
        ]);
        $result = (new TaskTools($this->storage($couch, $resp, $arcade)))->task_create('Demo', 'PrOj', dependsOn: ['T-PARENT']);
        $data = $result->getStructuredContent();
        $this->assertMatchesRegularExpression('/^T-[0-9A-F]{8}$/', $data['task']);
        $this->assertSame('pending', $data['status']);
        $this->assertSame('proj', $data['scope']);
        // text block: human-first one-liner
        $this->assertStringContainsString('Created task: Demo [pending, p2]', $result->toArray()['content'][0]['text']);
        // durable doc + graph vertex + dependency edge
        $this->assertSame('continuum_tasks/' . $data['task'], $couch->calls[0]['path']);
        $commands = array_column(array_column($arcade->calls, 'body'), 'command');
        $this->assertStringContainsString('UPDATE Task', implode("\n", $commands));
        $this->assertStringContainsString('DEPENDS_ON', implode("\n", $commands));
        // queued in ValKey under the scope queue
        $keys = array_map(fn($c) => $c[1] ?? '', $resp->calls);
        $this->assertContains('continuum:queue:proj', $keys);
    }

    public function testCreateRetriesOnIdCollision(): void {
        $couch = new FakeCouch([
            ['code' => 409, 'body' => ['error' => 'conflict']],                     // id already taken
            ['code' => 201, 'body' => ['id' => 'x', 'rev' => '1-a']],
            ['code' => 200, 'body' => ['uuids' => ['ev2']]],
            ['code' => 201, 'body' => ['id' => 'ev2', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_create('Retry');
        $this->assertMatchesRegularExpression('/^T-[0-9A-F]{8}$/', $result->getStructuredContent()['task']);
        $this->assertCount(4, $couch->calls);
    }

    public function testFailedCreateIsNeitherQueuedNorLogged(): void {
        $resp = new FakeRespClient([]);
        $couch = new FakeCouch([
            ['code' => 201, 'body' => ['id' => 'x', 'rev' => '1-a']],               // PUT task doc
            ['code' => 200, 'body' => ['ok' => true]],                              // DELETE task doc
        ]);
        $arcade = new FakeArcade([['code' => 503, 'body' => ['detail' => 'conflict detail']]]);
        try {
            (new TaskTools($this->storage($couch, $resp, $arcade)))->task_create('Demo', 'proj');
            $this->fail('expected the graph failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('conflict detail', $e->getMessage());
        }
        $this->assertSame(['PUT', 'DELETE'], array_column($couch->calls, 'verb'));
        $this->assertSame([], $resp->calls);
    }

    public function testCreateRejectsInvalidScope(): void {
        $this->expectException(\InvalidArgumentException::class);
        (new TaskTools($this->storage(new FakeCouch([]))))->task_create('X', '_bad');
    }

    public function testClaimSucceedsOnPendingTask(): void {
        $resp = new FakeRespClient([]);
        $arcade = new FakeArcade();
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null, 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev2']]],
            ['code' => 201, 'body' => ['id' => 'ev2', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch, $resp, $arcade)))->task_claim('T-1')->getStructuredContent();
        $this->assertSame('claimed', $result['status']);
        $this->assertSame('test-agent', $result['owner']);
        // MVCC rev supplied on the claim write
        $this->assertSame('1-a', $couch->calls[1]['data']['_rev']);
        // CLAIMED_BY edge recorded
        $commands = array_column(array_column($arcade->calls, 'body'), 'command');
        $this->assertStringContainsString('CLAIMED_BY', implode("\n", $commands));
    }

    /** A task_claim write path (load, save, event) for claim-recording tests. */
    private function claimableTask(): FakeCouch {
        return new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null, 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev2']]],
            ['code' => 201, 'body' => ['id' => 'ev2', 'rev' => '1-x']],
        ]);
    }

    /** Delegation certificate signed by $workstreamSecret, as carried on the wire. */
    private function sessionCert(string $session, string $workstream, string $workstreamSecret): string {
        $cert = [
            'not_after' => '2126-10-21T08:03:04+00:00',
            'session' => $session,
            'session_pubkey' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
            'workstream' => $workstream,
        ];
        $cert['ws_sig'] = base64_encode(sodium_crypto_sign_detached(
            \Continuum\Identity\Envelope::canonical(\Continuum\Identity\Cert::covered($cert)),
            $workstreamSecret
        ));
        return json_encode($cert, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function testClaimRecordsDeclaredSessionWithoutCertificate(): void {
        \Continuum\SessionContext::setDeclared('sess-a');
        $couch = $this->claimableTask();
        $result = (new TaskTools($this->storage($couch)))->task_claim('T-1')->getStructuredContent();
        $this->assertSame('sess-a', $result['session']);
        $this->assertSame('declared', $result['session_proof']);
        $this->assertSame('declared', $couch->calls[1]['data']['session_proof']);
        $this->assertSame('no certificate presented', $couch->calls[1]['data']['session_reason']);
        $this->assertArrayNotHasKey('session_workstream', $couch->calls[1]['data']);
    }

    public function testClaimRecordsProvedSessionWithValidCertificate(): void {
        $wsKeypair = sodium_crypto_sign_keypair();
        \Continuum\SessionContext::setDeclared('sess-a');
        \Continuum\SessionContext::setDeclaredCert($this->sessionCert(
            'sess-a', 'test-agent', sodium_crypto_sign_secretkey($wsKeypair)
        ));
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null, 'title' => 'T']],
            ['code' => 200, 'body' => [
                '_id' => 'test-agent',
                'pubkey' => base64_encode(sodium_crypto_sign_publickey($wsKeypair)),
                'status' => 'active',
            ]],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev2']]],
            ['code' => 201, 'body' => ['id' => 'ev2', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_claim('T-1')->getStructuredContent();
        $this->assertSame('sess-a', $result['session']);
        $this->assertSame('proved', $result['session_proof']);
        $saved = $couch->calls[2]['data'];
        $this->assertSame('proved', $saved['session_proof']);
        $this->assertSame('test-agent', $saved['session_workstream']);
        $this->assertArrayNotHasKey('session_reason', $saved);
    }

    public function testClaimDowngradesCertificateFromAnotherWorkstream(): void {
        // certificate is validly signed, but by a different workstream than
        // the one that authenticated this request
        $wsKeypair = sodium_crypto_sign_keypair();
        \Continuum\SessionContext::setDeclared('sess-a');
        \Continuum\SessionContext::setDeclaredCert($this->sessionCert(
            'sess-a', 'someone-else', sodium_crypto_sign_secretkey($wsKeypair)
        ));
        $couch = $this->claimableTask();
        $result = (new TaskTools($this->storage($couch)))->task_claim('T-1')->getStructuredContent();
        $this->assertSame('declared', $result['session_proof']);
        $this->assertStringContainsString("belongs to workstream 'someone-else'",
            $couch->calls[1]['data']['session_reason']);
    }

    public function testClaimWithoutSessionClearsProofFields(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '9-z', 'status' => 'pending', 'owner' => null, 'title' => 'T',
                'session' => 'stale', 'session_proof' => 'proved', 'session_workstream' => 'old']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev2']]],
            ['code' => 201, 'body' => ['id' => 'ev2', 'rev' => '1-x']],
        ]);
        (new TaskTools($this->storage($couch)))->task_claim('T-1');
        $saved = $couch->calls[1]['data'];
        foreach (['session', 'session_proof', 'session_workstream', 'session_reason'] as $field) {
            $this->assertArrayNotHasKey($field, $saved, "{$field} must not survive an unbound claim");
        }
    }

    public function testClaimOnHeldTaskElicitsStealConfirmation(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '3-c', 'status' => 'claimed', 'owner' => 'alice']],
        ]);
        try {
            (new TaskTools($this->storage($couch)))->task_claim('T-1');
            $this->fail('expected ElicitationRequired');
        } catch (ElicitationRequired $e) {
            $this->assertSame('confirm', $e->key);
            $this->assertStringContainsString('held by alice', $e->getMessage());
            $this->assertSame(['approve'], $e->schema['required']);
        }
        $this->assertCount(1, $couch->calls); // GET only; no mutation before an answer
    }

    public function testClaimStillRejectsNonStealableTask(): void {
        // done tasks have no owner to steal from and stay a plain failure
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '3-c', 'status' => 'done', 'owner' => null]],
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not claimable');
        (new TaskTools($this->storage($couch)))->task_claim('T-1');
    }

    public function testClaimStealApprovedTransfersOwnership(): void {
        $arcade = new FakeArcade();
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '3-c', 'status' => 'in_progress', 'owner' => 'alice', 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '4-d']],
            ['code' => 200, 'body' => ['uuids' => ['ev3']]],
            ['code' => 201, 'body' => ['id' => 'ev3', 'rev' => '1-y']],
        ]);
        $answer = ['action' => 'accept', 'content' => ['approve' => true]];
        $result = (new TaskTools($this->storage($couch, new FakeRespClient([]), $arcade)))->task_claim('T-1', $answer);
        $data = $result->getStructuredContent();
        $this->assertSame('claimed', $data['status']);
        $this->assertSame('test-agent', $data['owner']);
        // text block attributes the steal
        $this->assertStringContainsString('Stole claim from alice:', $result->toArray()['content'][0]['text']);
        // prior claim edge removed, event logged as a steal with attribution
        $deletes = array_filter(array_column(array_column($arcade->calls, 'body'), 'command') , fn($c) => is_string($c) && str_contains($c, 'DELETE'));
        $this->assertNotEmpty($deletes);
        $this->assertSame('task_steal', end($couch->calls)['data']['type']);
        $this->assertSame('alice', end($couch->calls)['data']['data']['from']);
    }

    public function testClaimStealDeclinedLeavesTaskUntouched(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '3-c', 'status' => 'claimed', 'owner' => 'alice']],
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('steal declined');
        (new TaskTools($this->storage($couch)))->task_claim('T-1', ['action' => 'decline', 'content' => []]);
    }

    public function testClaimConflictRaisesFriendlyError(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null]],
            ['code' => 409, 'body' => ['error' => 'conflict']],
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('changed concurrently');
        (new TaskTools($this->storage($couch)))->task_claim('T-1');
    }

    public function testClaimBindsDeclaredSession(): void {
        \Continuum\SessionContext::setDeclared('sess-42');
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null, 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev']]],
            ['code' => 201, 'body' => ['id' => 'ev', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_claim('T-1')->getStructuredContent();
        // _meta.session takes precedence and lands on the task card
        $this->assertSame('sess-42', $result['session']);
        $this->assertSame('sess-42', $couch->calls[1]['data']['session']);
    }

    public function testClaimFallsBackToTransportSessionId(): void {
        \Continuum\SessionContext::set('mcp-session-9');
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null, 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev']]],
            ['code' => 201, 'body' => ['id' => 'ev', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_claim('T-1')->getStructuredContent();
        $this->assertSame('mcp-session-9', $result['session']);
    }

    public function testClaimWithoutSessionLeavesTaskUnbound(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '1-a', 'status' => 'pending', 'owner' => null, 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '2-b']],
            ['code' => 200, 'body' => ['uuids' => ['ev']]],
            ['code' => 201, 'body' => ['id' => 'ev', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_claim('T-1')->getStructuredContent();
        $this->assertNull($result['session']);
        $this->assertArrayNotHasKey('session', $couch->calls[1]['data']);
    }

    public function testUpdateStatusReleasesSessionBinding(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '2-b', 'status' => 'in_progress', 'owner' => 'test-agent', 'title' => 'T', 'session' => 'sess-1']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '3-c']],
            ['code' => 200, 'body' => ['uuids' => ['ev']]],
            ['code' => 201, 'body' => ['id' => 'ev', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch)))->task_update_status('T-1', 'done')->getStructuredContent();
        $this->assertNull($result['session']);
        $this->assertArrayNotHasKey('session', $couch->calls[1]['data']);
    }

    public function testHandoffReleasesSessionBinding(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '4-d', 'status' => 'in_progress', 'owner' => 'test-agent', 'title' => 'T', 'scope' => 'proj', 'session' => 'sess-1']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '5-e']],
            ['code' => 200, 'body' => ['uuids' => ['ev4']]],
            ['code' => 201, 'body' => ['id' => 'ev4', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch, new FakeRespClient([]))))->task_handoff('T-1', 'halfway');
        $this->assertNull($result->getStructuredContent()['session']);
        $this->assertArrayNotHasKey('session', $couch->calls[1]['data']);
    }

    public function testUpdateStatusDoneReleasesClaimAndLogs(): void {
        $arcade = new FakeArcade();
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '2-b', 'status' => 'in_progress', 'owner' => 'test-agent', 'title' => 'T']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '3-c']],
            ['code' => 200, 'body' => ['uuids' => ['ev3']]],
            ['code' => 201, 'body' => ['id' => 'ev3', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch, null, $arcade)))->task_update_status('T-1', 'done', 'finished');
        $data = $result->getStructuredContent();
        $this->assertSame('done', $data['status']);
        $this->assertNull($data['owner']);
        $this->assertStringContainsString('— note recorded', $result->toArray()['content'][0]['text']);
        // note recorded on the doc
        $this->assertSame('finished', $couch->calls[1]['data']['notes'][0]['text']);
        // CLAIMED_BY edge removed (matched on the edge's task property)
        $commands = array_column(array_column($arcade->calls, 'body'), 'command');
        $this->assertStringContainsString('DELETE FROM CLAIMED_BY WHERE task = :t', implode("\n", $commands));
    }

    public function testUpdateStatusRequiresOwnership(): void {
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '2-b', 'status' => 'in_progress', 'owner' => 'bob']],
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('owned by bob');
        (new TaskTools($this->storage($couch)))->task_update_status('T-1', 'blocked');
    }

    public function testHandoffRequeuesAndClearsOwner(): void {
        $resp = new FakeRespClient([]);
        $couch = new FakeCouch([
            ['code' => 200, 'body' => ['_rev' => '4-d', 'status' => 'in_progress', 'owner' => 'test-agent', 'title' => 'T', 'scope' => 'proj']],
            ['code' => 201, 'body' => ['id' => 'T-1', 'rev' => '5-e']],
            ['code' => 200, 'body' => ['uuids' => ['ev4']]],
            ['code' => 201, 'body' => ['id' => 'ev4', 'rev' => '1-x']],
        ]);
        $result = (new TaskTools($this->storage($couch, $resp)))->task_handoff('T-1', 'halfway there', 'finish parsing');
        $data = $result->getStructuredContent();
        $this->assertSame('pending', $data['status']);
        $this->assertNull($data['owner']);
        $this->assertStringContainsString('Handed off', $result->toArray()['content'][0]['text']);
        $this->assertStringContainsString('halfway there', $result->toArray()['content'][0]['text']);
        $this->assertSame('halfway there', $couch->calls[1]['data']['handoffs'][0]['summary']);
        $keys = array_map(fn($c) => $c[1] ?? '', $resp->calls);
        $this->assertContains('continuum:queue:proj', $keys);
    }
}
