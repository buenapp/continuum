<?php

namespace Enchilada\Tortilla;

/* Enchilada Framework 3.0
 * Session Store
 *
 * File-backed MCP session registry shared by HttpSseTransport and
 * EmbeddedHttpTransport. One file per session, named by its 64-hex id,
 * holding the creation time; the file's mtime is the last use.
 *
 *   - create() writes a temp file and renames it into place, so a partial
 *     write never becomes a session. Any failure (directory missing and
 *     not creatable, short write on a full disk, failed rename) throws a
 *     \RuntimeException naming the path and the PHP error, and leaves no
 *     file behind. The caller must not hand the id out in that case.
 *   - exists() accepts only well-formed ids, treats sessions idle longer
 *     than the TTL as gone (and removes them), and refreshes the mtime of
 *     live sessions at most once per refresh period.
 *   - sweep() removes expired sessions and abandoned temp files. It can be
 *     budgeted (entries examined per call) and resumes where the previous
 *     call stopped, for reactor timers. sweepIfDue() runs one full sweep
 *     per period across all processes sharing the directory, for
 *     request-per-process hosts (PHP-FPM, mod_php).
 *
 * PHP warnings from filesystem calls are suppressed and folded into the
 * exception message, so nothing leaks into a response body when
 * display_errors is on.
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

class SessionStore implements SessionStoreInterface
{
	/** Default idle lifetime of a session, in seconds (7 days). */
	public const DEFAULT_TTL_SECONDS = 604800;

	/** Prefix of in-flight session files; never a valid id. */
	private const TEMP_PREFIX = '.tmp-';

	/** Marker whose mtime records the last sweepIfDue() run. */
	private const SWEEP_MARKER = '.sweep';

	/** Age after which a leftover temp file is removed by a sweep, in seconds. */
	private const TEMP_GRACE_SECONDS = 300;

	/** Upper bound of the refresh and sweep periods, in seconds. */
	private const PERIOD_MAX_SECONDS = 3600;

	private string $dir;

	/** Idle lifetime in seconds; 0 keeps sessions until deleted. */
	private int $ttlSeconds;

	/** @var resource|null Directory handle of a budgeted sweep in progress. */
	private $sweepHandle = null;

	/**
	 * @param string $dir        Session directory; created with mode 0700 on first use
	 * @param int    $ttlSeconds Idle lifetime (0 = never expire)
	 */
	public function __construct(string $dir, int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
	{
		$this->dir = rtrim($dir, '/\\');
		$this->setTtl($ttlSeconds);
	}

	public function __destruct()
	{
		if ($this->sweepHandle !== null) {
			closedir($this->sweepHandle);
		}
	}

	public function directory(): string
	{
		return $this->dir;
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
	 * Mint and persist a new session.
	 *
	 * @return string The new session id
	 * @throws \RuntimeException When the session could not be stored; no file is left behind
	 */
	public function create(): string
	{
		$this->ensureDirectory();

		$id = bin2hex(random_bytes(32));
		$file = $this->dir . '/' . $id;
		$temp = $this->dir . '/' . self::TEMP_PREFIX . $id;
		$data = (string) time();

		error_clear_last();
		$written = @file_put_contents($temp, $data);
		if ($written !== strlen($data)) {
			$reason = self::lastError('short write');
			@unlink($temp);
			throw new \RuntimeException("cannot write session file {$temp}: {$reason}");
		}

		error_clear_last();
		if (!@rename($temp, $file)) {
			$reason = self::lastError('rename failed');
			@unlink($temp);
			throw new \RuntimeException("cannot move session file into place at {$file}: {$reason}");
		}

		return $id;
	}

	/**
	 * Whether $id names a live session. Expired sessions are removed;
	 * live ones have their last-use time refreshed (best effort).
	 */
	public function exists(string $id): bool
	{
		if (!self::isValidId($id)) {
			return false;
		}

		$file = $this->dir . '/' . $id;
		clearstatcache(true, $file);
		$mtime = @filemtime($file);
		if ($mtime === false) {
			return false;
		}
		if ($this->ttlSeconds === 0) {
			return true;
		}

		$idle = time() - $mtime;
		if ($idle > $this->ttlSeconds) {
			@unlink($file);
			return false;
		}
		if ($idle >= $this->period()) {
			@touch($file);
		}
		return true;
	}

	/**
	 * Remove a session. Unknown or malformed ids are ignored.
	 */
	public function delete(string $id): void
	{
		if (self::isValidId($id)) {
			@unlink($this->dir . '/' . $id);
		}
	}

	/**
	 * Remove expired sessions and temp files older than the grace period.
	 *
	 * Examines at most $budget directory entries. A call that runs out of
	 * budget keeps its place and the next call continues from there; a
	 * call that reaches the end of the directory starts the next pass from
	 * the beginning. A missing or unreadable directory sweeps nothing.
	 *
	 * @param int $budget Directory entries to examine
	 * @return int Files removed
	 */
	public function sweep(int $budget = PHP_INT_MAX): int
	{
		if ($this->sweepHandle === null) {
			$handle = @opendir($this->dir);
			if ($handle === false) {
				return 0;
			}
			$this->sweepHandle = $handle;
		}

		$now = time();
		$removed = 0;
		for ($examined = 0; $examined < $budget; $examined++) {
			$name = readdir($this->sweepHandle);
			if ($name === false) {
				closedir($this->sweepHandle);
				$this->sweepHandle = null;
				break;
			}

			if (self::isValidId($name)) {
				if ($this->ttlSeconds === 0) {
					continue;
				}
				$limit = $this->ttlSeconds;
			} elseif (str_starts_with($name, self::TEMP_PREFIX)) {
				$limit = self::TEMP_GRACE_SECONDS;
			} else {
				continue;
			}

			$file = $this->dir . '/' . $name;
			clearstatcache(true, $file);
			$mtime = @filemtime($file);
			if ($mtime !== false && $now - $mtime > $limit && @unlink($file)) {
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Run a full sweep when none has run in this directory for one period.
	 * The marker is claimed before sweeping, so concurrent processes rarely
	 * sweep together (an overlap is harmless). When the marker cannot be
	 * written, nothing is swept.
	 *
	 * @return int Files removed
	 */
	public function sweepIfDue(): int
	{
		$marker = $this->dir . '/' . self::SWEEP_MARKER;
		clearstatcache(true, $marker);
		$last = @filemtime($marker);
		if ($last !== false && time() - $last < $this->period()) {
			return 0;
		}
		if (!@touch($marker)) {
			return 0;
		}
		return $this->sweep();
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
	 * @throws \RuntimeException When the directory is absent and cannot be created
	 */
	private function ensureDirectory(): void
	{
		clearstatcache(true, $this->dir);
		if (@is_dir($this->dir)) {
			return;
		}

		error_clear_last();
		if (!@mkdir($this->dir, 0700, true)) {
			$reason = self::lastError('mkdir failed');
			// Another process may have created it in the meantime.
			clearstatcache(true, $this->dir);
			if (!@is_dir($this->dir)) {
				throw new \RuntimeException("cannot create session directory {$this->dir}: {$reason}");
			}
		}
	}

	private static function lastError(string $fallback): string
	{
		return error_get_last()['message'] ?? $fallback;
	}
}
