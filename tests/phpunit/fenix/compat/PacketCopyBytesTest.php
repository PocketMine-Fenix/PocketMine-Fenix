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

namespace pocketmine\fenix\compat;

use PHPUnit\Framework\TestCase;
use pocketmine\utils\Process;
use function count;
use function dirname;
use function escapeshellarg;
use function json_decode;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

final class PacketCopyBytesTest extends TestCase{

	public function testTheCopiesAreLoaded() : void{
		ProtocolCopies::checkAutoloader(dirname(__DIR__, 4));
		self::assertGreaterThan(10, count(ProtocolCopies::getAll(dirname(__DIR__, 4))));
	}

	/**
	 * A packet that no plugin touched must be encoded to the same bytes as with the library's own classes. This also
	 * fails when the library was updated and "composer update-codegen" was not run.
	 */
	public function testUntouchedPacketsHaveTheSameBytesAsInTheLibrary() : void{
		$exitCode = Process::execute(escapeshellarg(PHP_BINARY) . " " . escapeshellarg(__DIR__ . "/packet-hashes.php"), $stdout, $stderr);
		self::assertSame(0, $exitCode, $stdout . $stderr);
		self::assertSame(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR), PacketHashes::make(false));
	}
}
