<?php

namespace Enchilada\Tortilla;

/* Enchilada Framework 3.0
 * Valkey Stream Client
 *
 * Small blocking RESP2 client implementing ValkeyCommandInterface using
 * only PHP's core stream functions, with no extension or package
 * requirement. It opens one lazy connection to the configured stream URI
 * (for example tcp://127.0.0.1:6379 or tls://host:6379) and reconnects
 * after a failed command. Connection, I/O, timeout, protocol and server
 * error replies throw \RuntimeException.
 *
 * The client sends commands exactly as given (no AUTH/SELECT replay), so
 * an adapter or the caller can issue those commands explicitly on a
 * persistent connection; a reconnect starts unauthenticated.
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

class ValkeyStreamClient implements ValkeyCommandInterface
{
	private string $endpoint;

	private float $timeout;

	/** @var resource|null */
	private $stream = null;

	/**
	 * @param string $endpoint Stream socket URI (default tcp://127.0.0.1:6379)
	 * @param float  $timeout  Connect and I/O timeout in seconds
	 */
	public function __construct(string $endpoint = 'tcp://127.0.0.1:6379', float $timeout = 5.0)
	{
		if ($endpoint === '') {
			throw new \InvalidArgumentException('Valkey endpoint must not be empty');
		}
		if (!is_finite($timeout) || $timeout <= 0.0) {
			throw new \InvalidArgumentException('Valkey timeout must be greater than 0 seconds');
		}
		$this->endpoint = $endpoint;
		$this->timeout = $timeout;
	}

	public function __destruct()
	{
		$this->close();
	}

	public function close(): void
	{
		if (is_resource($this->stream)) {
			@fclose($this->stream);
		}
		$this->stream = null;
	}

	public function command(string ...$args): mixed
	{
		if ($args === []) {
			throw new \InvalidArgumentException('Valkey command must not be empty');
		}

		$this->connect();
		try {
			$this->writeCommand($args);
			return $this->readReply();
		} catch (\RuntimeException $e) {
			$this->close();
			throw $e;
		}
	}

	/**
	 * @throws \RuntimeException When the stream cannot be opened
	 */
	private function connect(): void
	{
		if (is_resource($this->stream)) {
			return;
		}

		$errno = 0;
		$errstr = '';
		$stream = @stream_socket_client($this->endpoint, $errno, $errstr, $this->timeout);
		if ($stream === false) {
			$reason = $errstr !== '' ? $errstr : 'unknown error';
			throw new \RuntimeException("Valkey connection to {$this->endpoint} failed: {$reason} ({$errno})");
		}

		$seconds = (int) floor($this->timeout);
		$microseconds = (int) round(($this->timeout - $seconds) * 1000000);
		if ($microseconds >= 1000000) {
			$seconds++;
			$microseconds -= 1000000;
		}
		stream_set_blocking($stream, true);
		stream_set_timeout($stream, $seconds, $microseconds);
		$this->stream = $stream;
	}

	/**
	 * @param string[] $args
	 * @throws \RuntimeException When the command cannot be written
	 */
	private function writeCommand(array $args): void
	{
		$payload = '*' . count($args) . "\r\n";
		foreach ($args as $arg) {
			$payload .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
		}

		$offset = 0;
		$length = strlen($payload);
		while ($offset < $length) {
			$written = @fwrite($this->stream, substr($payload, $offset));
			if ($written === false || $written === 0) {
				$meta = @stream_get_meta_data($this->stream);
				$reason = ($meta['timed_out'] ?? false) ? 'timed out' : 'connection closed';
				throw new \RuntimeException("Valkey write to {$this->endpoint} failed: {$reason}");
			}
			$offset += $written;
		}
	}

	/**
	 * @throws \RuntimeException On malformed, error, timed-out or closed replies
	 */
	private function readReply(): mixed
	{
		$line = $this->readLine();
		if ($line === '') {
			throw new \RuntimeException("Valkey protocol error: empty reply from {$this->endpoint}");
		}

		$type = $line[0];
		$body = substr($line, 1);
		switch ($type) {
			case '+':
				return $body;
			case '-':
				throw new \RuntimeException("Valkey error: {$body}");
			case ':':
				if (preg_match('/^-?\d+$/', $body) !== 1) {
					throw new \RuntimeException("Valkey protocol error: invalid integer reply from {$this->endpoint}");
				}
				return (int) $body;
			case '$':
				$length = $this->parseLength($body);
				if ($length === -1) {
					return null;
				}
				$data = $this->readBytes($length);
				if ($this->readBytes(2) !== "\r\n") {
					throw new \RuntimeException("Valkey protocol error: missing bulk string terminator from {$this->endpoint}");
				}
				return $data;
			case '*':
				$count = $this->parseLength($body);
				if ($count === -1) {
					return null;
				}
				$items = [];
				for ($i = 0; $i < $count; $i++) {
					$items[] = $this->readReply();
				}
				return $items;
			default:
				throw new \RuntimeException("Valkey protocol error: unexpected reply type '{$type}' from {$this->endpoint}");
		}
	}

	private function readLine(): string
	{
		$line = @fgets($this->stream);
		if ($line === false) {
			$this->failRead();
		}
		if (!str_ends_with($line, "\r\n")) {
			throw new \RuntimeException("Valkey protocol error: incomplete line from {$this->endpoint}");
		}
		return substr($line, 0, -2);
	}

	private function readBytes(int $length): string
	{
		$data = '';
		while (strlen($data) < $length) {
			$chunk = @fread($this->stream, $length - strlen($data));
			if ($chunk === false || $chunk === '') {
				$this->failRead();
			}
			$data .= $chunk;
		}
		return $data;
	}

	private function parseLength(string $body): int
	{
		if (preg_match('/^-?\d+$/', $body) !== 1) {
			throw new \RuntimeException("Valkey protocol error: invalid length reply from {$this->endpoint}");
		}
		$length = (int) $body;
		if ($length < -1) {
			throw new \RuntimeException("Valkey protocol error: invalid length reply from {$this->endpoint}");
		}
		return $length;
	}

	private function failRead(): never
	{
		$meta = is_resource($this->stream) ? @stream_get_meta_data($this->stream) : [];
		$reason = ($meta['timed_out'] ?? false) ? 'timed out' : 'connection closed';
		throw new \RuntimeException("Valkey read from {$this->endpoint} failed: {$reason}");
	}
}
