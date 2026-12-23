# Changelog

All notable behavior changes ship in this file alongside the code that
introduces them (see AGENTS.md). Version parity is enforced between
`APPLICATION_VERSION`, the FreeBSD port's `DISTVERSION`, and the git tag.

## Unreleased

### Fixed

- Parallel `task_create`, `task_claim` and other task calls no longer fail
  with `ArcadeDB command failed (503)`. ArcadeDB rejects simultaneous writes
  to the same storage page, even for different tasks, and expects the
  transaction to be repeated. Every graph command now lets the server make
  up to 30 attempts.
- A `task_create` that still fails in the graph removes the task document it
  already stored. Previously the task stayed visible in `task_list` without
  a vertex, queue entry or event, and repeating the call made a duplicate.
- Parallel first requests against an empty ArcadeDB database no longer fail
  while creating the schema.

### Changed

- ArcadeDB error messages include the server's reason.

## 0.5.5 (2026-12-22)

### Changed

- `context_pack` keeps the embedding vectors of tasks and board entries in
  ValKey, so a ranked pack only sends the query and new or changed entries
  to the embeddings endpoint. Missing vectors are requested in batches and
  stored as they arrive, within 10 seconds per ranked list. Without ValKey
  the ranking still works, uncached.

## 0.5.4 (2026-12-22)

### Fixed

- Handshake-era sessions are stored through the Tortilla `SessionStore`
  (Tortilla re-vendored byte-identical from
  `e13a744f346ca653f83b42cb3b5097cdb29d0a38`, including the optional
  ValKey store; Continuum continues to use the file store). When a
  session cannot be stored, `initialize` returns HTTP 503 with JSON-RPC
  `-32603` and logs the cause, instead of handing out an
  `MCP-Session-Id` that every later request rejects. Session ids must
  be 64-hex; malformed ids are never read or deleted.
- `X-Api-Key` and `Authorization: Bearer` are read through
  `getallheaders()` / `apache_request_headers()` with a `$_SERVER`
  fallback, so Bearer auth works under Apache mod_php without
  `CGIPassAuth`.
- `context_pack` ranks by relevance when a board entry, task title or
  query is longer than the embedding model accepts. One oversized text
  used to fail the whole embeddings request, and the pack silently kept
  its default order. Ranking now uses the first `[embeddings] max_chars`
  characters of each text (default 2000); the pack still contains the
  full text. Ranking failures are written to the PHP error log.

### Changed

- Handshake-era sessions expire after 7 days idle and expired session
  files are swept. Previously a session lived until the client sent
  `DELETE`. Sessions from earlier releases count as idle since their
  creation; `UPGRADING.md` has a command that keeps them.

## 0.5.3 (2026-11-07)

### Added

- Proved versus declared session claims
  ([issue #6](https://pacyworld.dev/buenapp/continuum/issues/6), last
  work item): `params._meta.session_cert` can prove the declared session;
  anything else stays declared with the reason recorded. `task_claim`
  records and clears the proof fields with its binding, and
  `message_lease` reports the caller's proof for a scoped read. Registry
  failures also downgrade to declared before any lease mutation.
- Stable session-label routing and inactive-inbox visibility
  ([issue #19](https://pacyworld.dev/buenapp/continuum/issues/19)):
  `agent_register` accepts `sessionLabel`; `message_send` resolves it to
  the newest live registration and returns the resolved session.
  `board_status` includes per-session inbox depth and inactive-target
  counts without exposing message bodies.

### Fixed

- Session-targeted sends now require a live target session, closing the
  zero-presence exemption that silently stranded messages. Another session
  of the same identity can adopt an inactive target's messages after any
  active message lease expires, without changing signed envelope fields.
  Presence heartbeats now use the same declared session id as messaging.
- `message_send` rejected every spec-conformant `cert`. It required
  base64, but `docs/IDENTITY.md` 7.2 carries the delegation certificate
  as a JSON object string, which is what `Identity\Cert` parses and
  `Identity\Verify` verifies. `cert` is now shape-checked as a JSON object
  and stays otherwise opaque.

## 0.5.2 (2026-11-05)

### Fixed

- `blackboard_keys` now always returns a JSON array when unrelated board
  scopes sort before the selected scope. Preserving CouchDB row indexes
  produced an object and strict MCP clients rejected the result.

## 0.5.1 (2026-11-05)

### Fixed

- Board and task scopes are now case-insensitive and canonically lowercase
  at every tool, resource, storage, event-filter and subscription boundary
  ([issue #16](https://pacyworld.dev/buenapp/continuum/issues/16)).
  `HELIOFANE`, `Heliofane` and `heliofane` therefore address one namespace;
  board keys, task ids, session ids, agent ids and lock names remain exact.
- Added `bin/scope-migrate` to audit and merge existing case-split CouchDB
  documents and ValKey task queues. It defaults to a dry run, refuses
  same-key value conflicts before mutating anything, preserves task ids and
  queue order, deduplicates queued task ids, and supports no-op reruns.
- The FreeBSD package now installs the identity registry and identity
  runtime classes, plus the complete vendored MCP and HTTP runtime. The
  0.5.0 port omitted files required by the packaged server.

## 0.5.0 (2026-10-22)

### Changed

- Re-vendored libraries from upstream: EnchiladaMCP gains prompt and
  completion primitives and the `renamedFrom` hint map used by
  unknown-tool suggestions; Tortilla's HTTP client and stdio transport
  are current; EnchiladaHTTP is refreshed. No behavior change.

### Added

- OTLP request telemetry: set `[otlp] enabled = true` to emit one
  fire-and-forget structured log record per MCP request (method, tool,
  agent, duration, outcome) via `EnchiladaOTLP`. `endpoint` defaults to
  the central collector; `environment` defaults to `prod`. Telemetry
  failures never affect request handling; unset means zero overhead.
- Verifiable sender identity
  ([issue #6](https://pacyworld.dev/buenapp/continuum/issues/6), first
  slice): `docs/IDENTITY.md` pins the canonical envelope encoding, the
  delegation certificate and the three trust levels (end-to-end signed,
  Continuum attested, legacy) byte-exactly, with fixed test vectors;
  `Continuum\Identity\` holds the pure PHP + ext-sodium helpers
  (canonical encoding, cert parse/verify, envelope verification).
  `message_send` accepts optional opaque `sig`/`cert` (non-empty
  base64, stored and returned unchanged) and, when the new
  `[identity] sign_key_file` setting names Continuum's raw Ed25519 key
  material, attaches `attest`: a signature over the canonical envelope
  plus the authenticated workstream. Unset setting keeps every send
  byte-identical to before. `message_lease`/`message_inbox_pull` return
  the three optional fields (`MESSAGE_SCHEMA` gains them as string
  properties) and the XMPP bridge carries them in the sonya payload.
- Identity registry
  ([issue #6](https://pacyworld.dev/buenapp/continuum/issues/6)):
  workstream identity records (Ed25519 public key plus status) live in
  CouchDB db `identities` (doc id = workstream name) behind
  `ContinuumStorage::saveIdentity` / `loadIdentity` / `listIdentities`,
  served read-only as `continuum://identities` and
  `continuum://identities/{workstream}`. The registry is written only by
  the operator CLI `src/bin/identity-admin` (keygen, register, rotate,
  revoke, list); v1 has no registry write tools. `keygen` emits a raw
  64-byte Ed25519 secret key file for the operator's secret store and the
  server never touches workstream private keys. Revocation keeps the
  record so pre-revocation certificates remain verifiable. Provision the
  new `continuum_identities` database (see UPGRADING).

## 0.4.1 (2026-10-20)

### Added

- `message_lease` gains an `untargeted` scope flag
  ([issue #4](https://pacyworld.dev/buenapp/continuum/issues/4)):
  a session-scoped lease always swept untargeted mail, so with several
  sessions under one agent identity whichever session leased first took
  the deployment-level mail ahead of its own. `untargeted` (default
  true) keeps the current behaviour; `untargeted=false` leases only
  messages addressed to the declared session and requires one.

### Fixed

- `ContinuumStorageInterface::inboxLease` now declares the
  `$includeUntargeted` flag (defaulted) that `ContinuumStorage` already
  implements; PHP silently ignores surplus call arguments, so a
  4-arg-conformant implementation would have dropped the flag without
  any error.
- `message_send` task targeting
  ([issue #7](https://pacyworld.dev/buenapp/continuum/issues/7)): a
  `task` target resolved to the session bound to the task's claim even
  when `to` was a different agent, storing a session-targeted envelope
  that no session on the recipient could lease. The bound session is
  now derived only when `to` is the task's owner; otherwise the task
  rides as a reference and an explicit `session` argument is honored
  as-is. Sends carrying a session target are refused when the
  recipient has published session presence that does not include the
  target session; recipients without session presence stay allowed
  (first-use and legacy flows).
- `blackboard_read` output schema: the `value` property used the JSON
  Schema boolean shorthand (`true`) instead of an object subschema.
  Strict clients validating `tools/list` per the MCP TypeScript SDK
  (every `outputSchema.properties` entry must be an object) discarded
  the entire tool list, leaving Continuum tool-less in those clients
  (e.g. the llama.cpp web ui). `value` is now an open object subschema
  (any JSON type). New `ToolsOutputSchemaTest` guards the wire shape of
  every advertised output schema.

## 0.4.0 (2026-10-03)

### Added

- XMPP inbound hook (issue #3, first slice): `POST /mcp/xmpp-inbound`
  accepts one message stanza as JSON from the bridge sidecar and files
  it into the target agent's inbox through the normal envelope + audit
  path (`message_xmpp_inbound` event type). Only the agent named by
  `[xmpp] bridge_agent` may call it; without that setting the hook
  rejects every call, so the transport stays strictly optional.
- XMPP outbound (issue #3, second slice): when `[xmpp] socket` and
  `[xmpp] domain` are set, `message_send`/`message_broadcast` travel
  over XMPP through the bridge sidecar (`PUT /v1/send` on its unix
  socket). Targets are addressed as the bare JID `<identity>@<domain>`;
  a session target rides in the sonya payload (bridge-held identities
  own one stream, so a session-named resource would not exist; Sonya's
  own mesh addresses sessions as resources itself). `topic` maps to
  `<subject/>`, `replyTo` to `<thread>`. Bridge-side failures fail the
  send; there is no silent local-delivery fallback. Local inbox copies of bridge-sent mail
  arrive via the inbound hook, so the two paths never double-deliver.

## 0.3.0 (2026-10-01)

### Added

- Design proposal for the XMPP transport
  ([issue #3](https://pacyworld.dev/buenapp/continuum/issues/3)):
  `docs/XMPP-TRANSPORT.md` recommends a Zig sidecar on xmppd's
  `lib/xmppc` client core over an in-process PHP extension, and pins
  down the IPC/API shape plus the verified xmppd capability answers.

- Session/task-addressed messaging (implements
  [issue #2](https://pacyworld.dev/buenapp/continuum/issues/2)):
  - `message_send` gains optional `session`, `task`, `kind`
    (`notice|context|directive|control`), `priority` (`normal|urgent`),
    `expires` (ISO 8601), `replyTo`, and `epoch` (master epoch; allowed
    on `control` messages only) fields. Every message now
    carries an `M-XXXXXXXX` id. A `task` target resolves to the session
    bound to that task; sending to an unknown or unbound task fails
    rather than misdelivering.
  - New tools `message_lease` and `message_ack`: reads lease messages
    (the caller's session plus untargeted ones) instead of deleting
    them; an unacknowledged lease expires and returns the messages;
    `message_ack` deletes by id so redelivery is idempotent for the
    reader.
  - Clients declare their logical session as `params._meta.session`;
    it wins over the transport session id for inbox scoping and task
    binding. `task_claim` records that session on the task card
    (surfaced in task summaries as `session`); handoffs and terminal
    or pending statuses release the binding.
  - Sends, leases and acks are written to the event log
    (`message_lease` / `message_ack` event types).

### Changed

- `message_inbox_pull` keeps its destructive-read behavior but only
  ever touches untargeted, unleased, unexpired messages; anything
  addressed to a session is exclusively reachable through a
  session-scoped lease. Expired messages are dropped lazily by any
  inbox operation. Inbox reads/writes are optimistic-concurrency
  guarded (WATCH/MULTI/EXEC) instead of a bare LRANGE+LTRIM.

## 0.2.5 (2026-09-27)

### Changed

- Tool descriptions are tightened and now state the defaults that the
  generated input schemas do not carry (`tokenBudget`, `limit`,
  `ttlSeconds`, `priority`, `createIfMissing`). tools/list drops from
  1,691 to 1,551 tokens (Qwen tokenizer). Tool names, parameters and
  behavior are unchanged.

## 0.2.4 (2026-09-14)

### Changed

- Server instructions now steer human-facing presentation: task tables
  and summaries should lead with title/scope/status (and the linked
  Phorge id), with internal `T-XXXXXXXX` coordination ids included only
  when asked or when another agent will act on them. The instruction
  ships in the MCP `initialize` handshake, so every connected model
  receives it regardless of which tools it calls.

## 0.2.3 (2026-09-13)

### Changed

- Presence is session-scoped: one API key can back several concurrent
  agent sessions, and they no longer clobber each other's working-on
  notes. The transport session id (HTTP `MCP-Session-Id`; stdio
  synthesizes `stdio-<pid>`) keys a per-session presence record with a
  4h TTL refreshed on every beat. `agent_heartbeat`/`agent_register`
  gain a `session` field; stale session cards expire and prune
  themselves; agent freshness follows the newest session beat.
  Directory reads (`board_status`, `continuum://agents*`,
  `context_pack`) list sessions under their agent. Clients without a
  session id keep the legacy agent-level behavior (last writer wins).

## 0.2.2 (2026-09-13)

### Changed

- All tools now answer in the MCP 2025-06-18 dual format: the thirteen
  mutation-side tools (`task_create`, `task_claim`, `task_update_status`,
  `task_handoff`, `blackboard_write`, `blackboard_delete`,
  `advisory_lock_acquire`, `advisory_lock_release`, `agent_register`,
  `agent_heartbeat`, `message_send`, `message_inbox_pull`,
  `message_broadcast`, `promote_to_memory`) return a human-readable
  outcome sentence as the text block plus matching `structuredContent`,
  each with an advertised `outputSchema`. Structured payloads are
  byte-for-byte what these tools returned before; `bin/smoke-test` now
  consumes `structuredContent` for them.

## 0.2.1 (2026-09-13)

### Changed

- Read tools now answer in the MCP 2025-06-18 dual format: a human-first
  Markdown `content` text block plus matching `structuredContent`, with
  each read tool (`server_info`, `blackboard_read`, `blackboard_keys`,
  `task_list`, `advisory_lock_check`, `context_pack`, `board_status`,
  `coordination_event_log`) advertising an `outputSchema` on
  `tools/list`. `server_info` also gained the `readOnlyHint` annotation
  it always qualified for.
- Task presentation is human-first: `task_list`, `context_pack`, and
  `board_status` render task lines with the title (and linked Phorge
  task id) leading and the internal coordination id trailing
  (`- Fix parser [in_progress, p1, @zed] (T-68C9770B)`). Task summaries
  in tool output now include `phorge_task_id`. ID generation itself is
  unchanged.
- `promote_to_memory` is now registered only when `[heliofane]` is
  configured (both entry points) — capability discovery instead of a
  runtime "not configured" error. The `handoff` and `milestone_sync`
  prompt templates mention memory promotion only when the bridge exists,
  so unconfigured deployments never steer agents at a tool that isn't
  there.

## 0.2.0 (2026-09-13)

### Added

- MRTR elicitation for cross-owner operations (MCP 2026-07-28):
  - `task_claim` can now steal a task held by another agent
    (claimed/in_progress/blocked): the first call answers
    `input_required` with an elicitation form ("steal the claim?") on
    capability-capable modern clients; approving transfers ownership,
    clears the prior CLAIMED_BY edge, and logs a `task_steal` event
    with both parties. Declining keeps the task where it is.
  - `advisory_lock_release` can force-release a foreign lock the same
    way (expired/orphaned locks are the intended target); approvals log
    `advisory_lock_force_release` with the prior owner. Compare-and-delete
    semantics for owner releases are unchanged.
  - Both tools accept a `confirm` argument so non-MRTR clients (and
    scripts) answer deterministically without the round trip.
  - Blackboard deletes deliberately did NOT gain an override: entry
    deletion is an authorization rule (author/scope owner), not an
    advisory courtesy.
- MCP prompts + completion: the coordination contract is now
  discoverable as prompt templates (`session_bootstrap`,
  `claim_and_serve`, `handoff`, `milestone_sync`) via `prompts/list`
  and `prompts/get`; the bootstrap prompt links the context-pack
  resource for the requested scope. `completion/complete` suggests live
  values — scopes, task ids (open first), board keys (scope-aware via
  completion context), agent ids, lock names — for both prompt
  arguments and resource template placeholders. Unknown prompts/refs
  answer -32602; capabilities (`prompts`, `completions`) advertised on
  both entry points.
- Subscribe-and-Notify (MCP 2026-07-28): `subscriptions/listen` on the
  `/mcp` endpoint opens a long-lived SSE stream of
  `notifications/resources/updated` for the subscribed resource URIs —
  `continuum://tasks`, `continuum://tasks/{id}`, `continuum://board/...`,
  `continuum://locks`, `continuum://events`, `continuum://agents/...`.
  Mutations publish changed URIs through ValKey pub/sub (cross-worker
  fan-out); the supported set is `resourceSubscriptions` only.
  Bare heartbeat ticks deliberately do not notify; meta changes
  (register, working-on, capabilities, label) do. stdio acknowledges and
  gracefully closes listen requests (no multiplexing without a Comal
  loop). Legacy-era clients get -32601, matching their capability map.
- MCP resources: the board's read surface is now URI-addressable
  (`resources/list`, `resources/templates/list`, `resources/read`; the
  `resources` capability is advertised automatically). Tools remain the
  mutation side; nothing about the tool surface changed.
  - Statics: `continuum://board/index` (all scopes + keys with
    attribution), `continuum://tasks` (non-terminal tasks), `continuum://agents`
    (presence directory), `continuum://locks` (held advisory locks),
    `continuum://events` (50-event tail).
  - Templates: `continuum://board/{scope}/{key}`, `continuum://snapshot/{scope}`,
    `continuum://tasks/{id}` (full card incl. notes, handoffs, graph
    neighborhood), `continuum://agents/{id}`, `continuum://locks/{name}`,
    `continuum://events/since/{timestamp}`, and
    `continuum://context/pack/{scope}` — the session-start brief as a
    `text/markdown` resource clients can attach directly.
  - Per-read `lastModified` annotations come from the underlying doc
    timestamps (board entries, tasks, events) and heartbeat times
    (agents); `audience: assistant` on everything, `priority: 0.9` on the
    context pack. Read results carry `ttlMs: 0` on modern-protocol
    requests — the board is live data.
  - Registered on both entry points: `/mcp` (Streamable HTTP) and
    `bin/mcp-stdio`.
- Release engineering: BSD-3-Clause LICENSE, `ports/www/continuum`
  FreeBSD port (php84-continuum, installs to `/usr/local/www/continuum`,
  Apache front-stack vhost example under EXAMPLES).
- Metrics + CI (Phase 2 remainder):
  - `/metrics` (authenticated, Prometheus text format): live gauges
    `continuum_tasks_open`, `continuum_agents_registered`,
    `continuum_locks_held`, `continuum_info`; persisted counters
    (`continuum_tool_calls_total{tool=...}`, `continuum_mcp_requests_total`)
    and `continuum_http_request_duration` histogram in ValKey.
  - Per-tool counter + request duration instrumented at the transport
    edge, flushed after the request; metrics failures never propagate.
  - Forgejo Actions workflow runs `phpunit` on push.
- Phase 6 (bridges):
  - Milestone sync adapter seam (`Continuum\Bridge\MilestoneSyncAdapterInterface`)
    + `NullMilestoneSyncAdapter`. `task_claim` fires `started`;
    `task_update_status` fires `blocked`/`resolved` with reason/summary and
    `phorge_task_id`. No tracker implementation ships — the interface is
    the anti-corruption seam for a future Phorge/Conduit adapter;
    `[milestones] adapter` accepts only `none`.
  - `promote_to_memory` — distilled facts promoted to long-term memory
    (Heliofane) at handoff/completion via `HeliofaneMcpBridge`
    (initialize/SSE handshake, stateless-OK, `note` then `remember`
    fallback; Heliofane's textual `**ERROR**: ...` responses count as
    failures). Needs `[heliofane]` config; errors cleanly when unset.
    Write path live-verified against a local QA Heliofane instance.
  - `context_pack` gains `query` param + ranking seam: `LexicalRanker`
    default; `EmbeddingRanker` when `[embeddings] url` is set
    (OpenAI-compatible endpoint, cosine re-rank of tasks/board entries).
    Ranking failures degrade to default ordering, never break the pack.
- Phase 5 tool wave (liveness, messaging, visibility):
  - `agent_register` / `agent_heartbeat` — presence records with
    capabilities, label, and `working_on`; heartbeats are churn and are
    deliberately not logged.
  - `message_send` / `message_inbox_pull` / `message_broadcast` —
    per-agent inboxes with a destructive-read pull model; broadcast
    skips the sender and logs the recipient count.
  - `coordination_event_log` — read the append-only audit trail, newest first, with
    `type` / `scope` / `since` filters and a limit.
  - `board_status` — whole-board snapshot: agents with last-seen, open
    tasks with owners, held locks (enumerate via ValKey SCAN), board
    scopes, queue depths, recent events.
  - Read-only HTML dashboard at `GET /` (authenticated with any agent
    key; server-rendered, auto-refreshes).
- Phase 4 tool wave (blackboard core):
  - `blackboard_write` / `blackboard_read` / `blackboard_keys` /
    `blackboard_delete` — scoped board entries
    with per-entry attribution; deletes restricted to the author or the
    agent owning the scope; scope/key segments are validated (CouchDB
    reserves `_`-prefixed ids, `/` delimits scope from key).
  - `task_create` / `task_list` / `task_claim` / `task_update_status` /
    `task_handoff` — state machine `pending → claimed → in_progress →
    (blocked|review) → done/cancelled`; claims are MVCC-guarded so a raced
    claim fails with a conflict error instead of double-claiming; status
    changes and handoffs are owner-only; `done`/`cancelled` release the
    claim edge in the dependency graph; handoffs re-queue the task.
  - `advisory_lock_acquire` / `advisory_lock_release` / `advisory_lock_check` — advisory TTL locks;
    compare-and-delete release means a non-owner cannot steal a lock.
  - `context_pack` — the ranked, token-budgeted session-start brief
    (focused task with dependency graph neighborhood, open tasks, board
    entries, agent presence). Lexical ranking for now; embedding-based
    ranking slots in behind the same seam later.
- Every mutation is written to the append-only event log
  (`continuum_events`) with the calling `CONTINUUM_AGENT` identity.
- Tool surface is registered in both the HTTP entry point and the stdio
  transport (`bin/mcp-stdio`, fixed `stdio` identity).

### QA environment

- `bin/smoke-test`: end-to-end wire test driving a live server —
  health, initialize/discover, catalogs, task lifecycle, board
  round-trip via tools and resources, subscription stream with a forked
  listener, and the MRTR steal cycle (needs `--key2`). Ships in the
  port and runs against any URL + agent key. Companion doc: docs/QA.md
  (QA-environment setup, isolation rules, release QA checklist).

### Documentation

- README now covers the full MCP surface (resources, prompts,
  completion, subscriptions, MRTR elicitation), adds a Terminology
  section disambiguating Continuum board tasks from the MCP `tasks`
  extension (long-running tool calls — not implemented), and gains
  installation instructions (port package, source checkout, engine
  provisioning, verification). `pkg-descr` refreshed to match.

### Fixed (during live verification)

- ArcadeDB has no `DELETE EDGE` statement and no link traversal in `WHERE`;
  claim edges now carry a `task` property and removal matches on it.
- Task ids are random (`T-XXXXXXXX`) with retry-on-collision; CouchDB
  `_uuids` is sequential per node, so prefix-truncated uuids collided.

## 0.1.0 (unreleased baseline)

- Initial scaffold: Enchilada app skeleton, `/mcp` Streamable HTTP
  endpoint, per-agent API-key auth, `bin/mcp-stdio`, `server_info`.
- Storage layer: `Continuum\Storage\ContinuumStorage` facade over ValKey
  (ephemeral), CouchDB (durable), ArcadeDB (structural).
- Apache vhost sample for the estate front-stack serving model
  (`etc/apache24/continuum.conf.sample`).
