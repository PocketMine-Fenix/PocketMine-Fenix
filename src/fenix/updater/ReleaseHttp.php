<?php

/*
 *
 * This file is part of PocketMine-Fenix.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine-Fenix contributors
 * @link https://github.com/PocketMine-Fenix/PocketMine-Fenix
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\fenix\updater;

/**
 * PocketMine-Fenix: HTTP access used by the updater. Implementations must only talk HTTPS to allowed hosts.
 */
interface ReleaseHttp{
	/**
	 * Returns the body of a successful (200) response, following redirects.
	 *
	 * @param string[] $headers
	 * @phpstan-param list<string> $headers
	 *
	 * @throws UpdateException
	 */
	public function get(string $url, array $headers, int $timeoutSeconds, int $maxBytes) : string;

	/**
	 * Streams the body of a successful (200) response into $handle, following redirects, and returns the SHA-256
	 * (lowercase hex) of the bytes written. Nothing is buffered in memory.
	 *
	 * @param resource $handle
	 *
	 * @throws UpdateException
	 */
	public function download(string $url, $handle, int $timeoutSeconds, int $maxBytes) : string;
}
