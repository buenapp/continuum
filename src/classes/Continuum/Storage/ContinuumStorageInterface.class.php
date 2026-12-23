<?php

namespace Continuum\Storage;

/**
 * Unified storage contract for Continuum.
 *
 * Three engines behind one facade (see docs/PROTOTYPE.md §6):
 *   ephemeral  - ValKey  (queues, locks, signals, presence)
 *   durable    - CouchDB (plans, workflow snapshots, event log, task docs)
 *   structural - ArcadeDB (task dependency graph, agent relationships)
 */
interface ContinuumStorageInterface {

    /** Idempotent graph schema bootstrap; call once per process. */
    public function ensureSchema(): void;

    // --- Ephemeral (ValKey)
    public function enqueueTask(string $queue, string $taskId, array $payload): void;
    public function claimQueuedTask(string $queue): ?array;   // ['id'=>, 'payload'=>] or null
    public function releaseToQueue(string $queue, string $taskId): void;
    public function publishSignal(string $channel, array $signal): void;
    public function acquireLock(string $name, string $ownerId, int $ttlSeconds): bool;
    public function releaseLock(string $name, string $ownerId): bool;
    /** Break-glass release ignoring ownership (MRTR-confirmed steals only). */
    public function forceReleaseLock(string $name): bool;
    public function checkLock(string $name): ?array;
    public function heartbeat(string $agentId, array $meta = []): void;
    public function sessionHeartbeat(string $agentId, string $sessionId, array $meta = []): void;
    public function sessionRecords(string $agentId): array;   // sessionId => record (live only)
    public function agents(): array;
    public function presence(): array;   // agentId => newest beat across identity + sessions
    public function agentDirectory(): array;   // agentId => presence record with 'sessions'
    public function inboxPush(string $agentId, array $message): int;
    public function inboxDrain(string $agentId): array;
    public function inboxPull(string $agentId, int $limit): array;
    public function inboxLease(string $agentId, ?string $session, int $limit, int $ttlSeconds, bool $includeUntargeted = true): array;   // ['id'=>, 'expires_at'=>, 'messages'=>]
    public function inboxAck(string $agentId, array $ids): array;   // removed ids
    public function inboxSummary(string $agentId): array;   // non-destructive counts by target
    public function listLocks(): array;   // name => ['owner'=>, 'ttl_ms'=>]
    public function queueDepth(string $queue): int;

    // --- Durable (CouchDB)
    public function savePlan(string $planId, array $plan, ?string $rev = null): array;
    public function loadPlan(string $planId): ?array;
    public function saveIdentity(string $workstream, array $identity, ?string $rev = null): array;
    public function loadIdentity(string $workstream): ?array;
    public function listIdentities(): array;   // workstream => doc
    /** Store a new task, its vertex and dependency edges; all or nothing. */
    public function createTask(string $taskId, array $task, array $dependsOn = []): array;
    public function saveTask(string $taskId, array $task, ?string $rev = null): array;
    public function loadTask(string $taskId): ?array;
    public function listTaskIds(): array;
    public function listTaskDocs(): array;   // id => doc
    public function listBoardDocs(string $board): array;   // key => doc
    public function listBoardDocsAll(): array;   // "scope/key" => doc
    public function listEventDocs(): array;   // id => doc, unsorted
    public function newId(): string;
    public function appendLog(string $agentId, string $type, array $data): string;
    public function saveBoardEntry(string $board, string $key, array $entry, ?string $rev = null): array;
    public function loadBoardEntry(string $board, string $key): ?array;
    public function listBoardKeys(string $board): array;
    public function deleteBoardEntry(string $board, string $key, string $rev): void;
    /** Audit or merge legacy case-variant scopes; apply requires paused writes. */
    public function migrateScopes(bool $apply = false): array;

    // --- Structural (ArcadeDB)
    public function upsertTaskNode(string $taskId, array $props = []): void;
    public function linkTasks(string $childTaskId, string $parentTaskId): void;
    public function getDependencies(string $taskId): array;
    public function getDependents(string $taskId): array;
    public function mapAgentRelationship(string $agentId, string $taskId): void;
    public function unclaim(string $taskId): void;
}
