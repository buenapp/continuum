<?php

namespace Enchilada\Tortilla;

/* Enchilada Framework 3.0
 * Valkey Session Store
 *
 * Session registry backed by Valkey keys named <prefix><id> (default
 * mcp:session:<id>). Keys are created with an atomic SET NX and, unless
 * the TTL is 0, an expiry:
 *
 *   - create() stores a fresh 64-hex id with SET ... NX EX <ttl>. A nil
 *     reply or any unexpected reply throws \RuntimeException.
 *   - exists() validates the id, checks EXISTS, and refreshes the expiry
 *     at most once per refresh period by inspecting TTL and issuing
 *     EXPIRE only when the remaining lifetime has fallen behind.
 *   - delete() removes a valid id's key with DEL.
 *   - sweep() and sweepIfDue() return 0: Valkey expires keys server-side,
 *     so there are no local leftovers to collect.
 *
 * TTL 0 creates keys without an expiry; they live until deleted. Every
 * storage failure (connection error, error reply, unexpected reply)
 * throws \RuntimeException so the transports' fail-closed handling
 * applies. Keys hold only a creation timestamp, never credentials or
 * tokens.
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

class ValkeySessionStore implements SessionStoreInterface
{
	/** Upper bound of the refresh period, in seconds. */
	private const PERIOD_MAX_SECONDS = 3600;

	private ValkeyCommandInterface $client;

	private string $prefix;

	/** Idle lifetime in seconds; 0 keeps sessions until deleted. */
	private int $ttlSeconds;

	/**
	 * @param ValkeyCommandInterface $client     Command transport
	 * @param string                 $prefix     Key prefix (default mcp:session:)
	 * @param int                    $ttlSeconds Idle lifetime (0 = never expire)
	 */
	public function __construct(
		ValkeyCommandInterface $client,
		string $prefix = 'mcp:session:',
		int $ttlSeconds = SessionStore::DEFAULT_TTL_SECONDS
	) {
		if ($prefix === '') {
			throw new \InvalidArgumentException('Valkey session key prefix must not be empty');
		}
		$this->client = $client;
		$this->prefix = $prefix;
		$this->setTtl($ttlSeconds);
	}

	/**
	 * @param int $seconds Idle lifetime (0 = never expire)
	 */
	public function setTtl(int $seconds): void
	{
		if ($seconds < 0) {
			throw new \InvalidArgumentException('Session TTL must be >= 0 seconds');
		}
		$this->ttlSeconds = $seconds;
	}

	public function ttl(): int
	{
		return $this->ttlSeconds;
	}

	public static function isValidId(string $id): bool
	{
		return preg_match(SessionStoreInterface::ID_PATTERN, $id) === 1;
	}

	/**
	 * @return string The new 64-hex session id
	 * @throws \RuntimeException When the key could not be stored
	 */
	public function create(): string
	{
		$id = bin2hex(random_bytes(32));
		$key = $this->prefix . $id;
		$args = ['SET', $key, (string) time(), 'NX'];
		if ($this->ttlSeconds > 0) {
			$args[] = 'EX';
			$args[] = (string) $this->ttlSeconds;
		}

		$reply = $this->send(...$args);
		if ($reply === 'OK' || $reply === true) {
			return $id;
		}
		if ($reply === null) {
			throw new \RuntimeException("Valkey session store: session key {$key} already exists");
		}
		throw $this->unexpected('SET', $key);
	}

	/**
	 * Whether $id names a live session. Malformed ids are rejected
	 * without a storage lookup; the expiry is refreshed at most once per
	 * refresh period.
	 *
	 * @throws \RuntimeException When the store cannot be reached
	 */
	public function exists(string $id): bool
	{
		if (!self::isValidId($id)) {
			return false;
		}

		$key = $this->prefix . $id;
		$exists = $this->send('EXISTS', $key);
		if (!is_int($exists) || ($exists !== 0 && $exists !== 1)) {
			throw $this->unexpected('EXISTS', $key);
		}
		if ($exists === 0) {
			return false;
		}
		if ($this->ttlSeconds === 0) {
			return true;
		}

		$remaining = $this->send('TTL', $key);
		if (!is_int($remaining)) {
			throw $this->unexpected('TTL', $key);
		}
		if ($remaining === -2) {
			return false;
		}
		if ($remaining === -1) {
			return $this->refreshExpiry($key);
		}
		if ($remaining < 0) {
			throw $this->unexpected('TTL', $key);
		}
		if ($this->ttlSeconds - $remaining >= $this->period()) {
			return $this->refreshExpiry($key);
		}
		return true;
	}

	/**
	 * Remove a session. Unknown or malformed ids are ignored.
	 */
	public function delete(string $id): void
	{
		if (!self::isValidId($id)) {
			return;
		}

		$key = $this->prefix . $id;
		$deleted = $this->send('DEL', $key);
		if (!is_int($deleted) || ($deleted !== 0 && $deleted !== 1)) {
			throw $this->unexpected('DEL', $key);
		}
	}

	/**
	 * No-op: Valkey expires session keys server-side.
	 *
	 * @param int $budget Ignored
	 * @return int Always 0
	 */
	public function sweep(int $budget = PHP_INT_MAX): int
	{
		return 0;
	}

	/**
	 * No-op: Valkey expires session keys server-side.
	 *
	 * @return int Always 0
	 */
	public function sweepIfDue(): int
	{
		return 0;
	}

	/**
	 * @throws \RuntimeException When EXPIRE fails or the key disappeared
	 */
	private function refreshExpiry(string $key): bool
	{
		$expired = $this->send('EXPIRE', $key, (string) $this->ttlSeconds);
		if (!is_int($expired) || ($expired !== 0 && $expired !== 1)) {
			throw $this->unexpected('EXPIRE', $key);
		}
		return $expired === 1;
	}

	/**
	 * Refresh and sweep period: a quarter of the TTL, capped at one hour.
	 */
	private function period(): int
	{
		if ($this->ttlSeconds === 0) {
			return self::PERIOD_MAX_SECONDS;
		}
		return min(self::PERIOD_MAX_SECONDS, max(1, intdiv($this->ttlSeconds, 4)));
	}

	/**
	 * @throws \RuntimeException On any client failure
	 */
	private function send(string ...$args): mixed
	{
		$verb = $args[0] ?? 'command';
		try {
			return $this->client->command(...$args);
		} catch (\Throwable $e) {
			throw new \RuntimeException("Valkey session store {$verb} failed: " . $e->getMessage(), 0, $e);
		}
	}

	private function unexpected(string $verb, string $key): \RuntimeException
	{
		return new \RuntimeException("Valkey session store: {$verb} for {$key} returned an unexpected reply");
	}
}
