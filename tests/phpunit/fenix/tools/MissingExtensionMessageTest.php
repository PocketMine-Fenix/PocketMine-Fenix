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

namespace pocketmine\fenix\tools;

use PHPUnit\Framework\TestCase;
use function dirname;
use function fclose;
use function file_get_contents;
use function is_resource;
use function proc_close;
use function proc_open;
use function str_contains;
use function stream_get_contents;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * What src/PocketMine.php tells the owner when PHP lacks something the server needs.
 */
final class MissingExtensionMessageTest extends TestCase{

	public function testSaysHowToInstallTheRightPhp() : void{
		$root = dirname(__DIR__, 4);
		//-n: no php.ini, so no extension that is not built into the PHP binary
		$process = proc_open([PHP_BINARY, "-n", $root . "/src/PocketMine.php", "--version"], [1 => ["pipe", "w"]], $pipes);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$exitCode = proc_close($process);
		if(!str_contains($output, "does not satisfy some requirements")){
			self::markTestSkipped("This PHP has every required extension built in");
		}

		self::assertSame(1, $exitCode);
		$command = PHP_OS_FAMILY === "Windows" ?
			"irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex" :
			"curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | bash";
		self::assertStringContainsString($command, $output);
		self::assertStringContainsString($command, (string) file_get_contents($root . "/INSTALL.md"), "the same line as the install guide");
		self::assertStringNotContainsString("recompile", $output);
	}
}
