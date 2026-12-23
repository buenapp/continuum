# Continuum Storage Layer

`Continuum\Storage\ContinuumStorage` is the only class tools may talk to
(`src/classes/Continuum/Storage/`). It composes three engine adapters.

## Engine mapping

| Layer | Engine | Adapter | Holds |
|-------|--------|---------|-------|
| Ephemeral | ValKey | `ValKeyStore` | task queues, advisory TTL locks, signals, agent presence, inboxes |
| Durable | CouchDB | `CouchDBStore` | plans, task docs, board entries, workstream identity records, append-only event log |
| Structural | ArcadeDB | `ArcadeDBStore` | Task/Agent vertices, DEPENDS_ON/CLAIMED_BY edges |

## ValKey key schema (prefix `continuum:`)

- `queue:{scope}` LIST — pending task ids; scope is canonical lowercase
- `task:{id}` HASH — claim hand-off payload snapshot
- `lock:{name}` STR — advisory lock, value=owner, TTL enforced
- `agent:{id}` HASH + `agents` SET — presence/heartbeat
- `session:{agent}:{sid}` HASH — declared session presence, optional
  `session_label`, four-hour heartbeat TTL
- `inbox:{agentId}` LIST — JSON messages; inactive-session targets may be
  adopted by another session of the same identity after any active message
  lease expires, with signed envelope fields left unchanged
- `signal:{channel}` — PUBSUB channel (no persistence)
- `vec:{sha256}` STR: embedding vector for `context_pack` ranking (float32),
  written by `VectorCache`; the hash covers endpoint, model and ranked text,
  expiry 5 to 7 days, safe to delete at any time

Locks are acquire-by-`SET NX EX` and release by compare-and-delete Lua —
a non-owner can never release someone else's lock.

## CouchDB databases (prefix `continuum_`)

- `plans`, `tasks`, `events`, `boards`, `identities` — MVCC revisioned on
  write; a stale writer gets a 409, never a silent overwrite.
  `identities` holds workstream identity records (doc id = workstream
  name), written only by `src/bin/identity-admin`.
- `tasks` docs carry the claim's session binding (`session`) plus its
  proof level (`session_proof` = `proved`|`declared`,
  `session_workstream` or `session_reason`); all four are cleared when
  the binding is released. See `docs/IDENTITY.md` 12.
- `events` is append-only: every mutation logs
  `{agent, type, data, ts}` into it.

Board document ids are `{canonical-lowercase-scope}/{key}` and task documents
store the same canonical scope. Board keys, task ids and all non-scope
identifiers retain their exact case. `bin/scope-migrate` merges legacy
case-variant documents and queues; historical events are filtered
case-insensitively but never rewritten.

## ArcadeDB schema

Vertex types `Task` (unique index on `id`) and `Agent` (unique index on
`name`). `UPSERT` statements require those indexes; `ensureSchema()`
creates types/properties/indexes idempotently. Edges are traversed with
 `out()/in()` label hops (ArcadeDB dialect), not `.inV()`.

ArcadeDB uses optimistic concurrency per storage page: parallel writes to
one type can conflict even on different records, and the loser gets a 503
`ConcurrentModificationException`. `ArcadeDBStore::command()` therefore
sends `retries`, the number of attempts the server may make; each attempt
is a complete transaction. ArcadeDB's default is a single attempt.

`createTask()` writes the CouchDB document first and then the vertex and
`DEPENDS_ON` edges. If the graph write fails, it deletes both again.

## Configuration

Endpoints live in `settings.ini` sections `[valkey]`, `[couchdb]`,
`[arcadedb]` (see `settings.ini.sample`). `ContinuumStorage::fromSettings()`
builds the facade.

## Testing

- Unit suite: `phpunit` (fakes stub RESP/HTTP edges; no live services).
- Live checks run against the local dev jail engines (displaced ports;
  see jail `continuum`). Live verification is manual/integration for now.
