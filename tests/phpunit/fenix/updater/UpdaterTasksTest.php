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
use pocketmine\command\CommandSender;
use pocketmine\scheduler\AsyncPool;
use pocketmine\scheduler\AsyncTask;
use pocketmine\snooze\SleeperHandler;
use pocketmine\thread\ThreadSafeClassLoader;
use pocketmine\utils\MainLogger;
use function bin2hex;
use function define;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function is_dir;
use function microtime;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;
use function usleep;
use const DIRECTORY_SEPARATOR;

/**
 * Runs every updater AsyncTask on a real AsyncPool: constructing the task (thread-safe properties), moving it to a
 * worker thread, running it and completing it on the main thread. The tasks point at URLs that CurlReleaseHttp
 * refuses before connecting, so nothing goes over the network.
 */
final class UpdaterTasksTest extends TestCase{
	private const UNTRUSTED_REPOSITORY = "https://github.invalid/PocketMine-Fenix/PocketMine-Fenix";

	private AsyncPool $pool;
	private string $dir;
	private string $installed;

	protected function setUp() : void{
		@define('pocketmine\\COMPOSER_AUTOLOADER_PATH', dirname(__DIR__, 4) . '/vendor/autoload.php');
		$this->pool = new AsyncPool(1, 1024, new ThreadSafeClassLoader(), new MainLogger(null, false, "Main", new \DateTimeZone("UTC")), new SleeperHandler());
		$this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix-updater-tasks-" . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->installed = $this->dir . DIRECTORY_SEPARATOR . "PocketMine-Fenix.phar";
		file_put_contents($this->installed, "currently installed version");
	}

	protected function tearDown() : void{
		$this->pool->shutdown();
		foreach(self::files($this->dir) as $entry){
			unlink($this->dir . DIRECTORY_SEPARATOR . $entry);
		}
		if(is_dir($this->dir)){
			rmdir($this->dir);
		}
	}

	private function runToCompletion(AsyncTask $task) : void{
		$this->pool->submitTask($task);
		$deadline = microtime(true) + 30;
		while($this->pool->collectTasks()){
			if(microtime(true) > $deadline){
				self::fail("The task did not finish within 30 seconds");
			}
			usleep(20 * 1000);
		}
	}

	public function testReleaseCheckTaskRunsOnAWorker() : void{
		$checker = $this->createMock(GitHubUpdateChecker::class);
		$checker->expects(self::once())->method("checkUpdateError")->with(self::stringContains("untrusted host github.invalid"));
		$checker->expects(self::never())->method("onReleaseFetched");

		$this->runToCompletion(new GitHubReleaseCheckTask($checker, true, $this->installed, self::UNTRUSTED_REPOSITORY));
	}

	public function testBackgroundDownloadTaskRunsOnAWorker() : void{
		$checker = $this->createMock(GitHubUpdateChecker::class);
		$checker->expects(self::once())->method("onPredownloadFinished")->with("5.49.0", self::stringContains("untrusted host evil.example"));

		$task = AutoUpdateDownloadTask::forRelease(
			$checker,
			new GitHubRelease("5.49.0", false, "", 0, "", "https://evil.example/PocketMine-Fenix.phar", hash("sha256", "x")),
			$this->installed
		);
		self::assertNotNull($task);
		$this->runToCompletion($task);
		self::assertSame(["PocketMine-Fenix.phar", "PocketMine-Fenix.phar.update.lock"], self::files($this->dir));
	}

	public function testSelfUpdateTaskRunsOnAWorker() : void{
		$sender = $this->createMock(CommandSender::class);
		$sender->expects(self::once())->method("sendMessage")->with(self::logicalAnd(
			self::stringContains("Update failed"),
			self::stringContains("untrusted host github.invalid")
		));

		$this->runToCompletion(new SelfUpdateTask($sender, $this->installed, false, self::UNTRUSTED_REPOSITORY));
		self::assertSame("currently installed version", (string) @file_get_contents($this->installed));
	}

	public function testTaskPropertiesOnlyHoldThreadSafeValues() : void{
		//regression: AutoUpdateDownloadTask used to keep a GitHubRelease object, which pmmpthread refuses
		$checker = $this->createMock(GitHubUpdateChecker::class);
		$release = new GitHubRelease("5.49.0", false, "", 0, "", "https://github.com/x/PocketMine-Fenix.phar", hash("sha256", "x"));
		self::assertInstanceOf(AutoUpdateDownloadTask::class, AutoUpdateDownloadTask::forRelease($checker, $release, $this->installed));
		self::assertNull(AutoUpdateDownloadTask::forRelease($checker, new GitHubRelease("5.49.0", false, "", 0, "", null, null), $this->installed));
	}

	/**
	 * @return string[]
	 */
	private static function files(string $dir) : array{
		$files = [];
		$entries = is_dir($dir) ? scandir($dir) : false;
		foreach($entries === false ? [] : $entries as $entry){
			if($entry !== "." && $entry !== ".."){
				$files[] = $entry;
			}
		}
		return $files;
	}
}
