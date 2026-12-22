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
use function json_encode;
use function microtime;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;
use function usleep;
use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * Runs every updater AsyncTask on a real AsyncPool: constructing the task (thread-safe properties), moving it to a
 * worker thread, running it and completing it on the main thread. The tasks point at URLs that CurlReleaseHttp
 * refuses before connecting, so nothing goes over the network.
 */
final class UpdaterTasksTest extends TestCase{
	private const UNTRUSTED_REPOSITORY = "https://github.invalid/PocketMine-Fenix/PocketMine-Fenix";
	private const REPOSITORY = "https://github.com/PocketMine-Fenix/PocketMine-Fenix";

	private AsyncPool $pool;
	private string $dir;
	private string $installed;
	private ?string $serverDir = null;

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
		if($this->serverDir !== null){
			foreach(self::files($this->serverDir) as $entry){
				unlink($this->serverDir . DIRECTORY_SEPARATOR . $entry);
			}
			rmdir($this->serverDir);
		}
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
		$checker->expects(self::once())->method("onPredownloadFinished")->with("5.49.0", self::stringContains("untrusted host evil.example"), null);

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
	 * Publishes release 5.49.1 on the directory-backed test server and installs the running release (5.49.0).
	 */
	private function publishNewerRelease(string $fixture = "release-5.49.1.phar") : ReleaseSource{
		$server = $this->dir . DIRECTORY_SEPARATOR . "server";
		mkdir($server);
		$this->serverDir = $server;
		$phar = (string) file_get_contents(__DIR__ . "/fixtures/" . $fixture);
		$assetUrl = self::REPOSITORY . "/releases/download/5.49.1/PocketMine-Fenix.phar";
		DirectoryReleaseHttp::serve($server, GitHubRelease::latestApiUrl(self::REPOSITORY), json_encode([
			"tag_name" => "5.49.1",
			"prerelease" => false,
			"html_url" => self::REPOSITORY . "/releases/tag/5.49.1",
			"published_at" => "2026-11-28T00:00:00Z",
			"body" => "notes",
			"assets" => [["name" => "PocketMine-Fenix.phar", "browser_download_url" => $assetUrl, "digest" => "sha256:" . hash("sha256", $phar)]],
		], JSON_THROW_ON_ERROR));
		DirectoryReleaseHttp::serve($server, $assetUrl, $phar);
		file_put_contents($this->installed, (string) file_get_contents(__DIR__ . "/fixtures/release-5.49.0.phar"));
		return new ReleaseSource(DirectoryReleaseHttp::class, $server, 1);
	}

	public function testReleaseCheckTaskReturnsTheReleaseAcrossThreads() : void{
		$source = $this->publishNewerRelease();
		$checker = $this->createMock(GitHubUpdateChecker::class);
		$checker->expects(self::never())->method("checkUpdateError");
		$checker->expects(self::once())->method("onReleaseFetched")->with(
			self::callback(fn($release) : bool => $release instanceof GitHubRelease && $release->tag === "5.49.1" && $release->pharSha256 !== null),
			"5.49.0"
		);

		$this->runToCompletion(new GitHubReleaseCheckTask($checker, false, $this->installed, self::REPOSITORY, $source));
	}

	public function testBackgroundDownloadTaskWritesTheVerifiedRelease() : void{
		$source = $this->publishNewerRelease();
		$phar = (string) file_get_contents(__DIR__ . "/fixtures/release-5.49.1.phar");
		$checker = $this->createMock(GitHubUpdateChecker::class);
		$checker->expects(self::once())->method("onPredownloadFinished")->with("5.49.1", null, null);

		$task = AutoUpdateDownloadTask::forRelease(
			$checker,
			new GitHubRelease("5.49.1", false, "", 0, "", self::REPOSITORY . "/releases/download/5.49.1/PocketMine-Fenix.phar", hash("sha256", $phar)),
			$this->installed,
			$source
		);
		self::assertNotNull($task);
		$this->runToCompletion($task);
		$pending = new PendingUpdate($this->installed);
		self::assertSame($phar, (string) file_get_contents($pending->pendingPath()));
		self::assertSame("5.49.0", $pending->installedRelease(), "a background download does not install anything");
	}

	public function testSelfUpdateTaskInstallsTheReleaseInAWorker() : void{
		$source = $this->publishNewerRelease();
		$messages = [];
		$sender = $this->createMock(CommandSender::class);
		$sender->method("sendMessage")->willReturnCallback(function(string $message) use (&$messages) : void{
			$messages[] = $message;
		});

		$this->runToCompletion(new SelfUpdateTask($sender, $this->installed, false, self::REPOSITORY, $source, "5.49.0"));

		self::assertCount(2, $messages);
		self::assertStringContainsString("Installed PocketMine-Fenix 5.49.1", $messages[0]);
		self::assertStringContainsString("Release 5.49.0 is kept as PocketMine-Fenix.phar.old", $messages[1]);
		$pending = new PendingUpdate($this->installed);
		self::assertSame("5.49.1", $pending->installedRelease());
		self::assertSame("5.49.0", $pending->previousRelease());
		self::assertFalse($pending->hasPendingFile());
	}

	/**
	 * Runs /updatepm's task from release 5.49.0 against the published fixture.
	 *
	 * @return string[] what the sender was told
	 * @phpstan-return list<string>
	 */
	private function updateTo(string $fixture) : array{
		$source = $this->publishNewerRelease($fixture);
		$messages = [];
		$sender = $this->createMock(CommandSender::class);
		$sender->method("sendMessage")->willReturnCallback(function(string $message) use (&$messages) : void{
			$messages[] = $message;
		});
		$this->runToCompletion(new SelfUpdateTask($sender, $this->installed, false, self::REPOSITORY, $source, "5.49.0"));
		return $messages;
	}

	public function testSelfUpdateTaskKeepsTheInstalledVersionWhenTheNewOneDoesNotStart() : void{
		$messages = $this->updateTo("broken-5.49.1.phar");

		self::assertCount(1, $messages, "there is no verified download to put in place by hand");
		self::assertStringContainsString("Update failed", $messages[0]);
		self::assertStringContainsString("nothing was changed", $messages[0]);
		self::assertStringContainsString("Unable to find the Example (example) extension.", $messages[0]);
		$pending = new PendingUpdate($this->installed);
		self::assertSame("5.49.0", $pending->installedRelease());
		self::assertFalse($pending->hasPendingFile());
		self::assertDirectoryDoesNotExist($pending->trialFolderPath());
		self::assertFileDoesNotExist($pending->previousPath());
	}

	public function testSelfUpdateTaskSaysToCopyTheWorldsWhenTheirFormatChanges() : void{
		$messages = $this->updateTo("newworld-5.49.1.phar");

		self::assertCount(3, $messages);
		self::assertStringContainsString("Installed PocketMine-Fenix 5.49.1", $messages[0]);
		//copying the worlds of a running server gives a broken copy
		self::assertMatchesRegularExpression('/stop the server .*copy the worlds folder, then start it again/', $messages[2]);
		self::assertSame(1_000_000, (new PendingUpdate($this->installed))->installedWorldVersion());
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
