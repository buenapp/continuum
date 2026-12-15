<?php

namespace Enchilada\Tortilla;

/* Enchilada Framework 3.0
 * Valkey Command Interface
 *
 * Minimal command transport used by ValkeySessionStore. Implementations
 * send one Valkey command and return its decoded reply:
 *
 *   - simple strings and bulk strings as string
 *   - integers as int
 *   - nil as null
 *   - arrays as array
 *
 * Connection, protocol and server error replies must throw a
 * \RuntimeException. Tortilla ships no client library dependency; any
 * client adapter implementing this interface can back ValkeySessionStore.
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

interface ValkeyCommandInterface
{
	/**
	 * Execute one command, e.g. command('SET', $key, $value, 'NX', 'EX', '60').
	 *
	 * @param string ...$args Command name followed by its arguments
	 * @return mixed Decoded Valkey reply (string, int, array or null)
	 * @throws \RuntimeException On connection, protocol or server errors
	 */
	public function command(string ...$args): mixed;
}
