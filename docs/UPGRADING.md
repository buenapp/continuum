# Upgrading Continuum

Continuum follows semver. `UPGRADING.md` lists everything an operator must
do when moving between versions; it ships with the code that requires it.

## Unreleased

No action is required.

- Parallel task calls that failed with `ArcadeDB command failed (503)` in
  earlier releases may have left pending tasks behind, often as duplicates
  of a repeated `task_create`. They have no `task_create` event. They can be
  used normally: the next status change or claim adds the missing graph
  entry, but not missing `dependsOn` links. To remove a duplicate, claim it
  and set it to `cancelled`.

## 0.5.5

No action is required.

- `context_pack` ranking caches embedding vectors in ValKey under
  `continuum:vec:*`, about 4 bytes per vector dimension for each entry (3 KB
  with 768 dimensions). Vectors expire within 7 days.
- The cache starts empty. With many open tasks, the first ranked packs can
  be slow or keep their default order until it is filled; calling
  `context_pack` with a query once or twice after the upgrade fills it.
- 0.5.4 ignores the cached vectors, so a downgrade needs no cleanup.
- After replacing the embedding model without changing `[embeddings] url` or
  `model`, delete the cached vectors:

  ```sh
  valkey-cli --scan --pattern 'continuum:vec:*' | xargs -n 100 valkey-cli del
  ```

## 0.5.4

No storage migration is required, but refresh the session files right
before upgrading if clients should keep their sessions.

- Handshake-era sessions now expire after 7 days idle and expired session
  files are swept. A client with an expired session receives
  `Session not found` and must send a new `initialize`.
- Releases before 0.5.4 do not record when a session was last used, so
  0.5.4 counts the idle time of an existing session from its creation. A
  session created more than 7 days before the upgrade is removed even if
  it is in use. To give every existing session a new 7-day period, run
  this as root right before installing the new package (adjust the path if
  PHP uses another temporary directory):

  ```sh
  find /tmp/mcp-sessions -type f -exec touch {} +
  ```

- Session files have the same format in 0.5.3 and 0.5.4, so sessions
  survive a downgrade.
- The web user must be able to create and write the session directory
  (default `sys_get_temp_dir()/mcp-sessions`, mode `0700`). When a session
  cannot be stored, `initialize` answers HTTP 503 with JSON-RPC `-32603`
  and the cause is written to the PHP error log. Requests with an existing
  session id answer `Session not found` while the directory is unreadable.
- `Authorization: Bearer` no longer requires `CGIPassAuth` on Apache
  mod_php; `X-Api-Key` is unchanged.
- New optional setting `[embeddings] max_chars` (default 2000) limits how
  much of each text `context_pack` uses for ranking. The default fits
  embedding models with a 2048-token limit. Set about 500 for models
  limited to 512 tokens. If ranking fails, the PHP error log now has a
  line starting with `Continuum: context_pack ranking failed`.

## 0.5.3

No storage migration is required. Session-targeted sends now fail with
`session_inactive` when the recipient has no live presence for that exact
session, including first-use and expired-final-session cases. Recipients
must call `agent_register` or `agent_heartbeat` for the declared session;
untargeted sends and first-use untargeted delivery are unchanged.

Existing stranded messages need no rewrite: `message_lease` makes an
inactive target's unexpired messages available to another session of the
same identity once any active message lease expires. Signed and attested
envelopes retain their original target and remain verifiable.

`agent_register` gains an optional `sessionLabel`, distinct from the
identity-level human `label`. `message_send(sessionLabel=...)` selects the
newest live registration with that label and returns the resolved session.
`board_status` adds structured inbox summaries and per-session depth.

The 0.5.3 session-claim support is additive. Presenting
`params._meta.session_cert` can prove a declared session; without it,
claims remain declared and no identity provisioning is required.

## 0.5.2

No additional operator action. Upgrades from 0.5.0 or earlier must still run
the 0.5.1 scope migration below. This release also fixes `blackboard_keys`
result encoding when another scope appears first in CouchDB row order.

## 0.5.1 (case-insensitive scopes)

Board and task scopes are now canonically lowercase. Existing case-variant
data must be merged during a maintenance window with writers paused:

1. Upgrade the package, then run
   `php /usr/local/www/continuum/bin/scope-migrate`.
   This is a read-only audit using the installed `settings.ini`.
2. Review the reported moves and conflicts. A same-key board collision with
   different values requires a manual merge; the command changes nothing
   when any conflict exists.
3. With all MCP writes still paused, run
   `php /usr/local/www/continuum/bin/scope-migrate --apply`.
4. Run the dry-run command again. It must report that all scopes are
   canonical before writers resume.

The migration preserves board-key case, task ids, task/session bindings and
append-only events. ValKey queue merges are atomic and do not duplicate task
ids. Other identifiers and identity-certificate `scope` fields are unchanged.

## 0.5.0 (identity: registry + signed envelopes)

1. Create the CouchDB database `continuum_identities` (prefix
   configurable), alongside the databases from a fresh install.
2. Registry writes run through `bin/identity-admin` (keygen, register,
   rotate, revoke, list) only; the MCP surface
   (`continuum://identities[/{workstream}]`) is read-only. `keygen` writes
   a raw 64-byte Ed25519 secret key file for the operator to keep in a
   secret store; the server never loads workstream private keys.

The registry adds no settings keys; it rides the existing
`[couchdb]` config.

Additive messaging surface; no required operator action:

- OTLP request telemetry: opt in by setting `[otlp] enabled = true`
  (endpoint defaults to the central collector, `environment=prod`); a
  structured log record per MCP request goes out fire-and-forget, and
  telemetry failures never affect the server. Not configured = no change.

- `message_send` accepts optional `sig` (opaque base64) and `cert`
  (the delegation certificate as a JSON object string, stored and
  returned unchanged).
- `message_lease`/`message_inbox_pull` messages may carry `sig`,
  `cert` and `attest`; envelopes without them are unchanged.

New optional `params._meta.session_cert` (a delegation certificate for
the session named in `params._meta.session`) proves that session claim;
see `docs/IDENTITY.md` 12. Without it the claim is recorded as
`declared`, exactly as before, so nothing needs provisioning.

New optional setting `[identity] sign_key_file` naming a file with raw
sodium Ed25519 key material (64-byte secret key or 96-byte
`sodium_crypto_sign_keypair()` keypair). When set, every `message_send`
attaches `attest`, a signature over the canonical envelope plus the
authenticated workstream; publish the matching public key in the
identity registry as workstream `continuum` so receivers can pin it.
Leave it unset and sends behave exactly as before. See
`docs/IDENTITY.md` for the byte-exact spec and verification rules.

## 0.4.1 (messaging hardening + strict-client schema fix)

No operator action: no new settings keys, no engine schema changes.

Client-visible behavior changes to know about:

- `message_send`: a `task` target now inherits the task's bound session
  only when the recipient is the task's owner; sends carrying a session
  target are refused when the recipient has published session presence
  that does not include it (issue #7).
- `message_lease` accepts an optional `untargeted` flag (default true;
  unchanged behavior when omitted) (issue #4).

## 0.4.0 (XMPP transport)

Additive: new endpoint `POST /mcp/xmpp-inbound` for the bridge sidecar
(issue #3). Operators who want the XMPP transport add
`[xmpp] bridge_agent = <name>` naming which agent key the sidecar
presents on the hook; unset means the hook refuses everything (existing
behavior).

Outbound: setting `[xmpp] socket` + `[xmpp] domain` routes
`message_send`/`message_broadcast` through the bridge sidecar over
XMPP. Leave them unset and delivery stays local-inbox only. Both halves
are independent: hook-only (receive) or socket-only configurations are
valid.

## 0.3.0 (messaging targeting + lease/ack)

No operator action: no new settings keys, no engine schema changes, and
existing inboxes need no migration (messages without an id or targeting
fields are simply untargeted, as before).

Client-visible changes:

- `message_send` accepts optional `session`, `task`, `kind`,
  `priority`, `expires`, `replyTo`, `epoch` (control-kind only); its
  result gains the message `id`.
  A `task` target resolves to the session recorded on the task by its
  claim and fails when the task is unknown or unbound.
- New tools `message_lease` (non-destructive, session-scoped read) and
  `message_ack` (delete by id). Session-scoped readers should declare
  `params._meta.session` on their MCP requests; it also makes
  `task_claim` bind the task to that session. Without a declared
  session, the transport session id (`MCP-Session-Id`) is used.
- `message_inbox_pull` is unchanged for untargeted messages, but it no
  longer returns session-addressed or currently leased messages at all;
  those require `message_lease`. This is the fix for cross-session
  misdelivery under a shared agent identity.
- Task summaries (all `task_*` outputs and `task_list`) gain a
  `session` field, null when the task is unbound. Consumers that skip
  unknown fields are unaffected.

## 0.2.5

No operator action. Tool descriptions only; no protocol, setting, or schema
changes.

## 0.2.4

No operator action. The packaged server instructions now steer agent-level
presentation of internal task ids; clients receive it in the `initialize`
handshake automatically.

## 0.2.3

Additive only: `agent_heartbeat`/`agent_register` results gain a
`session` field (null for session-less clients), and directory outputs
(`board_status`, `continuum://agents[/{id}]`) gain a `sessions` array
per agent. Consumers that skip unknown fields are unaffected. Presence
semantics change for clients sending `MCP-Session-Id`: working-on notes
are per-session instead of last-writer-wins per identity.

## 0.2.2

Same migration as 0.2.1, extended to the remaining thirteen tools:
mutations (`task_create`, `task_claim`, `task_update_status`,
`task_handoff`, `blackboard_write`, `blackboard_delete`,
`advisory_lock_acquire`, `advisory_lock_release`, `agent_register`,
`agent_heartbeat`, `message_send`, `message_inbox_pull`,
`message_broadcast`, `promote_to_memory`) now also return dual format —
their `result.content[0].text` is a human-readable sentence, and the
machine payload is `result.structuredContent`. Clients that were
JSON-parsing the text block must switch to `structuredContent`; the
packaged `bin/smoke-test` already does.

## 0.2.1

No operator action: no settings keys, no engine schema changes, no
deploy differences beyond `pkg upgrade`-equivalents once tagged.
Clients/scripts that parse read-tool output out of
`result.content[0].text` as JSON must switch to
`result.structuredContent` — for the eight read tools the text block is
now Markdown. Tools without a schema (mutations) still return
JSON-encoded text exactly as before.

## 0.2.0

`pkg upgrade` is sufficient: no settings keys, no engine schema changes;
the tool surface is unchanged (see the compatibility notes below for
behavior details). Everything added is capability-advertised and
optional.

## 0.1.0

First tagged release: `v0.1.0` == port `DISTVERSION` == `APPLICATION_VERSION`.
Package: `php84-continuum` from the estate pkg repo. Fresh installs:

1. `cp /usr/local/www/continuum/config/settings.ini.sample settings.ini`
   and fill in `[agents]` keys + engine endpoints.
2. Create the CouchDB databases `continuum_plans`, `continuum_tasks`,
   `continuum_events`, `continuum_boards` (prefix configurable).
3. Create the ArcadeDB database named in `[arcadedb] database`
   (default `continuum`); the graph schema (Task/Agent vertices,
   DEPENDS_ON/CLAIMED_BY edges) is ensured automatically at startup.
4. Point the Apache vhost at `/usr/local/www/continuum/public/` (see the
   packaged `continuum.conf.sample` example) or run
   `/usr/local/www/continuum/bin/mcp-stdio`.
5. Verify read-only: `/health` probe and a `server_info` tools/call.

## Compatibility notes

- **MRTR elicitation (0.2.0)**: `task_claim` and
  `advisory_lock_release` gained an optional `confirm` argument;
  existing calls without it behave exactly as before, except that
  claiming a task another agent holds now yields a confirmation
  challenge (2026-07-28 clients with the elicitation capability:
  interactive prompt; everyone else: a tool-level error explaining the
  `confirm` escape hatch) instead of the old "not claimable" failure.
  Owner-only releases and the blackboard delete restriction are
  unchanged.


- **MCP resources, prompts, completion (0.2.0)**: purely additive.
  The server now advertises the `resources`, `prompts`, and
  `completions` capabilities and answers the corresponding method
  families. No settings keys, no engine schema changes, and the tool
  surface is unchanged — clients that ignore them are unaffected.
- **Subscriptions (0.2.0)**: `subscriptions/listen` answers only on
  the 2026-07-28 protocol revision; legacy clients see -32601 and are
  unaffected. Each open listen stream holds one PHP worker for its
  lifetime — size the pool if many agents will keep subscriptions open
  (agents that only read don't need them).


- **CLAIMED_BY edges** carry a `task` property (added during Phase 4).
  Edges created without it will not be removed by `task_update_status`
  done/cancelled or `task_handoff`; delete them by rid:
  `SELECT FROM CLAIMED_BY` then `DELETE FROM CLAIMED_BY WHERE @rid = <rid>`.
