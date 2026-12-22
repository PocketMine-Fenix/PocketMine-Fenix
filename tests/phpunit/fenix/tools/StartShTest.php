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
use function bin2hex;
use function chmod;
use function copy;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use const DIRECTORY_SEPARATOR;
use const PHP_OS_FAMILY;

/**
 * Runs start.sh with a stand-in for PHP that ends the way the test asks for.
 */
final class StartShTest extends TestCase{
	private const FILES = ["start.sh", "fake-php", "args.txt", "PocketMine-Fenix.phar"];

	private string $dir;
	private string $bash = "bash";

	protected function setUp() : void{
		if(PHP_OS_FAMILY === "Windows"){
			//"bash" alone would find the one of WSL
			$this->bash = "C:\\Program Files\\Git\\bin\\bash.exe";
			if(!is_file($this->bash)){
				self::markTestSkipped("Git Bash is not installed");
			}
		}
		$this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix-start-sh-" . bin2hex(random_bytes(4));
		mkdir($this->dir);
		copy(dirname(__DIR__, 4) . "/start.sh", $this->dir . "/start.sh");
		file_put_contents($this->dir . "/PocketMine-Fenix.phar", "");
	}

	protected function tearDown() : void{
		foreach(self::FILES as $file){
			if(is_file($this->dir . DIRECTORY_SEPARATOR . $file)){
				unlink($this->dir . DIRECTORY_SEPARATOR . $file);
			}
		}
		rmdir($this->dir);
	}

	/**
	 * @param string[] $arguments for the server
	 * @phpstan-param list<string> $arguments
	 *
	 * @return array{int, string} exit code and output of start.sh
	 */
	private function start(int $serverExitCode, array $arguments = []) : array{
		//the script's own checks of PHP use -r; anything else is the start of the server
		file_put_contents($this->dir . "/fake-php", "#!/bin/sh\n[ \"\$1\" = \"-r\" ] && exit 0\necho \"\$*\" > args.txt\nexit $serverExitCode\n");
		chmod($this->dir . "/fake-php", 0755);

		$process = proc_open([$this->bash, "start.sh", "-p", "./fake-php", ...$arguments], [1 => ["pipe", "w"]], $pipes, $this->dir);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		return [proc_close($process), $output];
	}

	public function testKilledBySigkillIsExplained() : void{
		[$exitCode, $output] = $this->start(137);
		self::assertSame(137, $exitCode);
		self::assertStringContainsString("forcibly killed", $output);
		self::assertStringContainsString("OOM Killer", $output);
		//the server also ends with SIGKILL after a crash, which must not read as a memory problem only
		self::assertStringContainsString("after a crash", $output);
	}

	public function testStoppedBySigtermIsNotAWarning() : void{
		[$exitCode, $output] = $this->start(143);
		self::assertSame(143, $exitCode);
		self::assertSame("", trim($output));
	}

	public function testOnlyTheServerArgumentsReachTheServer() : void{
		[$exitCode, $output] = $this->start(0, ["--data=elsewhere", "--no-wizard"]);
		self::assertSame(0, $exitCode, $output);
		//with "-p ./fake-php" still in front, PHP would stop reading options there and ignore --data
		self::assertSame("./PocketMine-Fenix.phar --data=elsewhere --no-wizard", trim((string) file_get_contents($this->dir . "/args.txt")));
	}
}
