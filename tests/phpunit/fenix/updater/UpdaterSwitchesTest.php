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

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\performance\ProfileOverlay;
use pocketmine\fenix\privacy\ExternalReports;
use pocketmine\utils\Config;
use pocketmine\YmlServerProperties as Yml;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function copy;
use function fclose;
use function glob;
use function json_decode;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;
use const PHP_BINARY;

/**
 * auto-updater.* given on the command line: upstream's getPropertyBool() reads (bool) "false" as true, so
 * `--auto-updater.enabled=false` used to keep checking GitHub.
 */
final class UpdaterSwitchesTest extends TestCase{
	private string $dir;

	protected function setUp() : void{
		ProfileOverlay::reset();
		ExternalReports::reset();
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-updater-switches-test-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
		copy(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"), Path::join($this->dir, "pocketmine.yml"));
	}

	protected function tearDown() : void{
		ProfileOverlay::reset();
		ExternalReports::reset();
		$files = glob(Path::join($this->dir, "*"));
		foreach($files === false ? [] : $files as $file){
			unlink($file);
		}
		rmdir($this->dir);
	}

	/**
	 * getopt() only sees the process's own arguments, so this runs a separate PHP process with the options under test.
	 *
	 * @return mixed[]
	 */
	private function runWithArguments(string ...$arguments) : array{
		$command = [PHP_BINARY, Path::join(__DIR__, "fixtures", "updater-switches.php")];
		foreach($arguments as $argument){
			$command[] = $argument; //options first: getopt() stops at the first argument that is not an option
		}
		$command[] = Path::join(__DIR__, "..", "..", "..", "..", "vendor", "autoload.php");
		$command[] = $this->dir;
		$process = proc_open($command, [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
		self::assertIsResource($process);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), (string) $stderr);
		$result = json_decode((string) $stdout, true);
		self::assertIsArray($result, (string) $stdout . $stderr);
		return $result;
	}

	public function testDefaultsFromTheShippedPocketmineYml() : void{
		self::assertSame(["enabled" => true, "autoDownload" => false], $this->runWithArguments());
	}

	public function testCommandLineOffWordsTurnTheSwitchesOff() : void{
		foreach(["false", "FALSE", "off", "no", "0"] as $off){
			self::assertSame(
				["enabled" => false, "autoDownload" => false],
				$this->runWithArguments("--auto-updater.enabled=$off", "--auto-updater.auto-download=$off"),
				"value \"$off\""
			);
		}
	}

	public function testCommandLineOnWordsTurnTheSwitchesOn() : void{
		$yml = new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML);
		$yml->setNested(Yml::AUTO_UPDATER_ENABLED, false);
		$yml->save();
		self::assertSame(
			["enabled" => true, "autoDownload" => true],
			$this->runWithArguments("--auto-updater.enabled=true", "--auto-updater.auto-download=on")
		);
	}

	public function testPocketmineYmlValueIsUsedWithoutCommandLine() : void{
		$yml = new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML);
		$yml->setNested(Yml::AUTO_UPDATER_ENABLED, false);
		$yml->setNested(GitHubUpdateChecker::CONFIG_AUTO_DOWNLOAD, true);
		$yml->save();
		self::assertSame(["enabled" => false, "autoDownload" => true], $this->runWithArguments());
	}
}
