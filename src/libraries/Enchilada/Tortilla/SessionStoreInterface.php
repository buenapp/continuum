<?php

namespace Enchilada\Tortilla;

/* Enchilada Framework 3.0
 * Session Store Interface
 *
 * Storage contract for handshake-era MCP sessions shared by
 * HttpSseTransport and EmbeddedHttpTransport. Implementations persist a
 * session id minted by create(), report whether an id is live, delete it,
 * and apply idle expiry under the configured TTL.
 *
 * Every storage operation (create(), exists(), delete(), sweep(),
 * sweepIfDue()) throws a \RuntimeException on storage failures so the
 * transports fail closed; malformed ids are rejected without touching
 * storage.
 *
 * Software License Agreement (BSD License)
 *
 * Copyright (c) 2026, The Daniel Morante Company, Inc.
 * All rights reserved.
 *
 * Redistribution and use of this software in source and binary forms,
 * with or without modification, are permitted provided that the following
 * conditions are met:
 *
 *   Redistributions of source code must retain the above copyright notice,
 *   this list of conditions and the following disclaimer.
 *
 *   Redistributions in binary form must reproduce the above copyright notice,
 *   this list of conditions and the following disclaimer in the documentation
 *   and/or other materials provided with the distribution.
 *
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS"
 * AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE
 * IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE
 * ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT OWNER OR CONTRIBUTORS BE
 * LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR
 * CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF
 * SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS
 * INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN
 * CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
 * ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE
 * POSSIBILITY OF SUCH DAMAGE.
 */

interface SessionStoreInterface
{
	/** Valid session ids: 32 random bytes, hex encoded. */
	public const ID_PATTERN = '/^[0-9a-f]{64}$/';

	/**
	 * Mint and persist a new session.
	 *
	 * @return string The new 64-hex session id
	 * @throws \RuntimeException When the session could not be stored
	 */
	public function create(): string;

	/**
	 * Whether $id names a live session. Malformed ids are rejected without
	 * a storage lookup; live sessions have their expiry refreshed at most
	 * once per refresh period.
	 *
	 * @throws \RuntimeException When the store cannot be reached
	 */
	public function exists(string $id): bool;

	/**
	 * Remove a session. Unknown or malformed ids are ignored.
	 *
	 * @throws \RuntimeException When the store cannot be reached
	 */
	public function delete(string $id): void;

	/**
	 * Remove expired sessions, examining at most $budget entries.
	 *
	 * @return int Sessions removed
	 * @throws \RuntimeException When the store cannot be reached
	 */
	public function sweep(int $budget = PHP_INT_MAX): int;

	/**
	 * Run a periodic cleanup when one is due.
	 *
	 * @return int Sessions removed
	 * @throws \RuntimeException When the store cannot be reached
	 */
	public function sweepIfDue(): int;

	/**
	 * @param int $seconds Idle lifetime (0 = never expire)
	 * @throws \InvalidArgumentException When $seconds is negative
	 */
	public function setTtl(int $seconds): void;

	/**
	 * @return int Configured idle lifetime in seconds (0 = never expire)
	 */
	public function ttl(): int;
}
