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
use pocketmine\data\bedrock\WorldDataVersions;
use pocketmine\fenix\FenixVersion;
use function bin2hex;
use function count;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function hash;
use function is_array;
use function is_dir;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;
use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * Runs the updater against a fake GitHub release served from memory; nothing contacts GitHub.
 */
final class ReleaseUpdaterTest extends TestCase{
	/** The release of the running server in these tests: release-5.49.0.phar, not FenixVersion::RELEASE */
	private const RUNNING_RELEASE = "5.49.0";
	private const API_URL = "https://api.github.com/repos/PocketMine-Fenix/PocketMine-Fenix/releases/latest";
	private const ASSET_URL = "https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/download/5.49.0/PocketMine-Fenix.phar";

	private string $dir;
	private string $installed;
	/** release-5.49.0.phar: the running release, installed at the start of every test */
	private string $installedPhar;
	private string $goodPhar;
	/** release-5.49.1.phar */
	private string $newerPhar;

	protected function setUp() : void{
		$this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix-updater-test-" . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->installed = $this->dir . DIRECTORY_SEPARATOR . "PocketMine-Fenix.phar";
		$this->installedPhar = self::fixture("release-5.49.0.phar");
		file_put_contents($this->installed, $this->installedPhar);
		$this->goodPhar = $this->installedPhar;
		$this->newerPhar = self::fixture("release-5.49.1.phar");
	}

	protected function tearDown() : void{
		foreach(self::files($this->dir) as $file){
			unlink($this->dir . DIRECTORY_SEPARATOR . $file);
		}
		if(is_dir($this->dir)){
			rmdir($this->dir);
		}
	}

	private static function fixture(string $name) : string{
		$data = file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . "fixtures" . DIRECTORY_SEPARATOR . $name);
		self::assertIsString($data);
		return $data;
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private static function files(string $dir) : array{
		$entries = is_dir($dir) ? scandir($dir) : false;
		$files = [];
		foreach($entries === false ? [] : $entries as $entry){
			if($entry !== "." && $entry !== ".."){
				$files[] = $entry;
			}
		}
		return $files;
	}

	/**
	 * @phpstan-param list<array<string, mixed>> $assets
	 */
	private static function releaseJson(string $tag, array $assets) : string{
		return json_encode([
			"tag_name" => $tag,
			"prerelease" => false,
			"html_url" => "https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/tag/$tag",
			"published_at" => "2026-11-28T00:00:00Z",
			"body" => "notes",
			"assets" => $assets,
		], JSON_THROW_ON_ERROR);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function pharAsset(?string $digest) : array{
		$asset = ["name" => "PocketMine-Fenix.phar", "browser_download_url" => self::ASSET_URL];
		if($digest !== null){
			$asset["digest"] = $digest;
		}
		return $asset;
	}

	/**
	 * Fake release: the API answers with $tag and $digest, the asset URL serves $download.
	 */
	private function release(string $tag, ?string $digest, string $download) : GitHubRelease{
		$http = new FakeReleaseHttp([
			self::API_URL => self::releaseJson($tag, [self::pharAsset($digest)]),
			self::ASSET_URL => $download,
		]);
		$this->http = $http;
		return GitHubRelease::fetchLatest($http, "https://github.com/PocketMine-Fenix/PocketMine-Fenix", "test");
	}

	private FakeReleaseHttp $http;

	private function prepare(GitHubRelease $release) : PendingUpdate{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		$pending->prepare(new ReleaseDownloader($this->http, minPharSize: 1), $release);
		return $pending;
	}

	private function assertNothingInstalled() : void{
		self::assertSame($this->installedPhar, file_get_contents($this->installed));
		$files = self::files($this->dir);
		self::assertContains("PocketMine-Fenix.phar", $files);
		foreach($files as $file){
			self::assertContains($file, ["PocketMine-Fenix.phar", "PocketMine-Fenix.phar.update.lock"], "no partial or temporary files may be left behind");
		}
	}

	public function testGoodReleaseIsDownloadedVerifiedAndSwapped() : void{
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", $this->goodPhar), $this->goodPhar);
		$pending = $this->prepare($release);

		self::assertSame($this->goodPhar, file_get_contents($pending->pendingPath()));
		self::assertTrue($pending->isPendingRelease($release));

		$pending->swap();
		self::assertSame($this->goodPhar, file_get_contents($this->installed));
		self::assertSame($this->installedPhar, file_get_contents($pending->previousPath()));
	}

	public function testWrongDigestIsRejected() : void{
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", "something else"), $this->goodPhar);
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/does not match the SHA-256 digest/');
		try{
			$this->prepare($release);
		}finally{
			$this->assertNothingInstalled();
		}
	}

	public function testTruncatedDownloadIsRejected() : void{
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", $this->goodPhar), substr($this->goodPhar, 0, strlen($this->goodPhar) - 20));
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/does not match the SHA-256 digest/');
		try{
			$this->prepare($release);
		}finally{
			$this->assertNothingInstalled();
		}
	}

	public function testTruncatedPharIsRejectedEvenIfTheDigestMatches() : void{
		$truncated = substr($this->goodPhar, 0, strlen($this->goodPhar) - 20);
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", $truncated), $truncated);
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/not a valid phar/');
		try{
			$this->prepare($release);
		}finally{
			$this->assertNothingInstalled();
		}
	}

	public function testWrongVersionIsRejected() : void{
		$release = $this->release("5.49.1", "sha256:" . hash("sha256", $this->goodPhar), $this->goodPhar);
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/reports release 5\.49\.0, expected 5\.49\.1/');
		try{
			$this->prepare($release);
		}finally{
			$this->assertNothingInstalled();
		}
	}

	public function testDevelopmentBuildIsRejected() : void{
		$dev = self::fixture("dev-5.49.0.phar");
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", $dev), $dev);
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/development build/');
		try{
			$this->prepare($release);
		}finally{
			$this->assertNothingInstalled();
		}
	}

	public function testReleaseWithoutDigestIsRefused() : void{
		$release = $this->release("5.49.0", null, $this->goodPhar);
		self::assertNull($release->pharSha256);
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/does not publish a SHA-256 digest/');
		try{
			$this->prepare($release);
		}finally{
			$this->assertNothingInstalled();
			self::assertNotContains(self::ASSET_URL, $this->http->requested, "nothing may be downloaded without a digest");
		}
	}

	public function testOnlyTheExactAssetNameIsUsed() : void{
		$release = GitHubRelease::fromApiResponse(self::releaseJson("5.49.0", [
			["name" => "PocketMine-Fenix.phar.zip", "browser_download_url" => self::ASSET_URL, "digest" => "sha256:" . hash("sha256", "x")],
			["name" => "Other.phar", "browser_download_url" => self::ASSET_URL, "digest" => "sha256:" . hash("sha256", "x")],
		]));
		self::assertNull($release->pharUrl);
		self::assertNull($release->pharSha256);
	}

	public function testUnexpectedTagIsRejected() : void{
		$this->expectException(UpdateException::class);
		GitHubRelease::fromApiResponse(self::releaseJson("5.49.0-evil\$(id)", []));
	}

	public function testStalePendingDownloadIsReplaced() : void{
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", $this->goodPhar), $this->goodPhar);
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		file_put_contents($pending->pendingPath(), "an older, partial or foreign download");
		self::assertFalse($pending->isPendingRelease($release));

		$this->prepare($release);
		self::assertSame($this->goodPhar, file_get_contents($pending->pendingPath()));
	}

	private function newerRelease(string $phar = "", string $tag = "5.49.1") : GitHubRelease{
		$phar = $phar !== "" ? $phar : $this->newerPhar;
		return $this->release($tag, "sha256:" . hash("sha256", $phar), $phar);
	}

	private function installNewer(PendingUpdate $pending, string $phar = "", string $tag = "5.49.1") : string{
		$release = $this->newerRelease($phar, $tag);
		return $pending->install(new ReleaseDownloader($this->http, minPharSize: 1), $release);
	}

	public function testAReleaseThatDoesNotStartIsNotInstalled() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		try{
			$this->installNewer($pending, self::fixture("broken-5.49.1.phar"));
			self::fail("a release that exits with an error must not be installed");
		}catch(UpdateException $e){
			self::assertStringContainsString("exit code 1", $e->getMessage());
		}
		$this->assertNothingInstalled();
	}

	public function testTheFolderOfAnInterruptedTrialIsRemovedAtTheNextStart() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		mkdir($pending->trialFolderPath() . "/cache", 0777, true);
		file_put_contents($pending->trialFolderPath() . "/cache/server.tar", "partial");

		self::assertSame(0, $pending->removeLeftovers(), "not a copy of a previous version");
		self::assertDirectoryDoesNotExist($pending->trialFolderPath());
		self::assertSame($this->installedPhar, file_get_contents($this->installed));
	}

	public function testTheWorldFormatOfTheInstalledReleaseIsRead() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		self::assertNull($pending->installedWorldVersion(), "releases up to 5.49.0 do not say");
		file_put_contents($this->installed, self::fixture("newworld-5.49.1.phar"));
		self::assertSame(1_000_000, $pending->installedWorldVersion());
		//and this is what the build writes for the releases to come
		self::assertSame(WorldDataVersions::NETWORK, FenixVersion::pharMetadata()["fenix_world_version"]);
	}

	public function testInstallKeepsACopyOfThePreviousVersion() : void{
		$release = $this->newerRelease();
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		self::assertSame(PendingUpdate::INSTALLED, $pending->install(new ReleaseDownloader($this->http, minPharSize: 1), $release));

		self::assertSame($this->newerPhar, file_get_contents($this->installed));
		self::assertSame($this->installedPhar, file_get_contents($pending->previousPath()));
		self::assertSame("5.49.0", $pending->previousRelease());
		self::assertFalse($pending->hasPendingFile());
		self::assertSame("5.49.1", $pending->installedRelease());
	}

	public function testASecondUpdateBeforeTheRestartKeepsTheKnownGoodBackup() : void{
		$release = $this->newerRelease();
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		$downloader = new ReleaseDownloader($this->http, minPharSize: 1);
		$pending->install($downloader, $release);
		$requestsAfterFirstInstall = count($this->http->requested);

		self::assertSame(PendingUpdate::ALREADY_INSTALLED, $pending->install($downloader, $release));
		self::assertSame($this->installedPhar, file_get_contents($pending->previousPath()), "the backup of the version before the update must survive");
		self::assertSame($this->newerPhar, file_get_contents($this->installed));

		$pending->predownload($downloader, $release);
		self::assertFalse($pending->hasPendingFile(), "an installed release is not downloaded again");
		self::assertCount($requestsAfterFirstInstall, $this->http->requested, "nothing is downloaded again");
	}

	public function testANewerReleaseBeforeTheRestartKeepsTheVersionThatRan() : void{
		//running 5.49.0: /updatepm installs 5.49.1, then 5.49.2 is published before anyone restarted
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		$this->installNewer($pending);
		self::assertSame("5.49.0", $pending->previousRelease());

		$latest = self::fixture("release-5.49.2.phar");
		self::assertSame(PendingUpdate::INSTALLED, $this->installNewer($pending, $latest, "5.49.2"));
		self::assertSame($latest, file_get_contents($this->installed));
		self::assertSame($this->installedPhar, file_get_contents($pending->previousPath()), "5.49.1 never ran, so 5.49.0 stays the backup");
	}

	public function testAfterARestartTheVersionThatRanBecomesTheBackup() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		$this->installNewer($pending);

		//the server restarted on 5.49.1; the next update keeps 5.49.1
		$restarted = new PendingUpdate($this->installed, "5.49.1");
		$latest = self::fixture("release-5.49.2.phar");
		$this->installNewer($restarted, $latest, "5.49.2");
		self::assertSame($this->newerPhar, file_get_contents($restarted->previousPath()));
	}

	public function testAReleaseThatIsNotNewerThanTheInstalledFileIsRefused() : void{
		file_put_contents($this->installed, self::fixture("release-5.49.2.phar"));
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		try{
			$this->installNewer($pending);
			self::fail("5.49.1 must not replace an installed 5.49.2");
		}catch(UpdateException $e){
			self::assertStringContainsString("already has release 5.49.2", $e->getMessage());
		}
		self::assertSame(self::fixture("release-5.49.2.phar"), file_get_contents($this->installed));
		self::assertFalse($pending->hasPendingFile(), "nothing is downloaded");
		self::assertFileDoesNotExist($pending->previousPath());
	}

	public function testAnInstalledFileThatIsNotAReleasePharDoesNotReplaceTheBackup() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		file_put_contents($pending->previousPath(), $this->installedPhar);
		file_put_contents($this->installed, "a damaged or foreign file");
		$this->installNewer($pending);
		self::assertSame($this->newerPhar, file_get_contents($this->installed));
		self::assertSame($this->installedPhar, file_get_contents($pending->previousPath()));
	}

	public function testWithoutABackupEvenAnUnknownInstalledFileIsKept() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		file_put_contents($this->installed, "a phar without Fenix metadata");
		$this->installNewer($pending);
		self::assertSame($this->newerPhar, file_get_contents($this->installed));
		self::assertSame("a phar without Fenix metadata", file_get_contents($pending->previousPath()), "with no backup yet, whatever was installed is kept");
	}

	public function testABackgroundDownloadOfAnOlderReleaseReportsTheInstalledOne() : void{
		file_put_contents($this->installed, self::fixture("release-5.49.2.phar"));
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		$release = $this->newerRelease();
		self::assertSame("5.49.2", $pending->predownload(new ReleaseDownloader($this->http, minPharSize: 1), $release));
		self::assertFalse($pending->hasPendingFile());
		self::assertNotContains(self::ASSET_URL, $this->http->requested, "nothing is downloaded");

		file_put_contents($this->installed, $this->installedPhar);
		self::assertNull($pending->predownload(new ReleaseDownloader($this->http, minPharSize: 1), $release));
		self::assertTrue($pending->isPendingRelease($release));
	}

	public function testTheNextUpdateReplacesTheBackup() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		file_put_contents($pending->previousPath(), "an old backup");
		$this->installNewer($pending);
		self::assertSame($this->installedPhar, file_get_contents($pending->previousPath()));
	}

	public function testPredownloadAndInstallShareOneLock() : void{
		$release = $this->newerRelease();
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		$downloader = new ReleaseDownloader($this->http, minPharSize: 1);

		$lock = UpdateLock::acquire($this->installed);
		try{
			foreach([
				fn() => $pending->predownload($downloader, $release),
				fn() => $pending->install($downloader, $release),
			] as $operation){
				try{
					$operation();
					self::fail("the operation must not run while another one holds the lock");
				}catch(UpdateException $e){
					self::assertStringContainsString("in progress", $e->getMessage());
				}
			}
			self::assertSame($this->installedPhar, file_get_contents($this->installed));
			self::assertFalse($pending->hasPendingFile());
		}finally{
			$lock->release();
		}

		$pending->predownload($downloader, $release);
		self::assertTrue($pending->isPendingRelease($release));
	}

	public function testFailedSwapKeepsTheInstalledVersion() : void{
		$pending = new PendingUpdate($this->installed, self::RUNNING_RELEASE);
		try{
			$pending->swap(); //nothing is pending
			self::fail("swap() without a pending file must fail");
		}catch(UpdateException){
			//expected
		}
		self::assertSame($this->installedPhar, file_get_contents($this->installed));
		self::assertFileDoesNotExist($pending->previousPath());
	}

	public function testTheInstalledReleaseIsReadFromTheFileNotFromThePharCache() : void{
		//the phar extension caches archives by path for the whole process: after /updatepm replaced the installed
		//file, new \Phar() on that path still describes the old file
		file_put_contents($this->installed, $this->goodPhar);
		$cached = (new \Phar($this->installed))->getMetadata(["allowed_classes" => false]);
		self::assertSame("5.49.0", is_array($cached) ? $cached["fenix_release"] : null);

		file_put_contents($this->installed, self::fixture("release-5.49.1.phar"));
		self::assertSame("5.49.1", (new PendingUpdate($this->installed, self::RUNNING_RELEASE))->installedRelease());
	}

	public function testOnlyTheFinalResponseIsWrittenAndDownloadsAreStreamed() : void{
		$release = $this->release("5.49.0", "sha256:" . hash("sha256", $this->goodPhar), $this->goodPhar);
		$destination = $this->dir . DIRECTORY_SEPARATOR . "downloaded.phar";
		(new ReleaseDownloader($this->http, minPharSize: 1))->downloadVerified($release, $destination);
		self::assertSame($this->goodPhar, file_get_contents($destination));
		self::assertSame(1, $this->http->downloads, "the phar is fetched with download(), not get()");
	}

	public function testTheRealPharIsUpdatedNotThePharCache() : void{
		$cache = "phar://C:/Temp/PocketMine-Fenix-phar-cache.0/PMM2158.tmp.tar";
		self::assertSame("C:/servers/survival/PocketMine-Fenix.phar", RunningPhar::resolve("C:/servers/survival/PocketMine-Fenix.phar", "C:/Temp/PocketMine-Fenix-phar-cache.0/PMM2158.tmp.tar"));
		self::assertSame("/srv/PocketMine-Fenix.phar", RunningPhar::resolve(null, "/srv/PocketMine-Fenix.phar"));
		self::assertNull(RunningPhar::resolve(null, ""), "running from source has nothing to update");
		self::assertNotSame($cache, RunningPhar::resolve("C:/servers/survival/PocketMine-Fenix.phar", $cache));
	}

	public function testReleasesAreComparedWithTheFenixReleaseNumber() : void{
		$running = FenixVersion::version();
		self::assertTrue(GitHubUpdateChecker::isNewerThanRunning(($running->getMajor() + 1) . ".0.0"));
		self::assertFalse(GitHubUpdateChecker::isNewerThanRunning("5.48.0"), "older Fenix releases are never offered");
		self::assertSame(FenixVersion::IS_DEVELOPMENT_BUILD, GitHubUpdateChecker::isNewerThanRunning(FenixVersion::RELEASE),
			"a development build is offered the release of the same number, a release build is not offered itself");
		self::assertFalse(GitHubUpdateChecker::isNewerThanRunning("not-a-version"));
	}

	public function testPrereleaseChannelsSeePrereleases() : void{
		$draft = ["tag_name" => "9.9.9", "draft" => true, "prerelease" => false, "assets" => []];
		$pre = ["tag_name" => "5.50.0", "draft" => false, "prerelease" => true, "assets" => []];
		$stable = ["tag_name" => "5.49.0", "draft" => false, "prerelease" => false, "assets" => []];
		$http = new FakeReleaseHttp([
			"https://api.github.com/repos/PocketMine-Fenix/PocketMine-Fenix/releases?per_page=20" => json_encode([$draft, $pre, $stable], JSON_THROW_ON_ERROR),
			self::API_URL => json_encode($stable, JSON_THROW_ON_ERROR),
		]);
		$repo = "https://github.com/PocketMine-Fenix/PocketMine-Fenix";

		$latest = GitHubRelease::fetchLatest($http, $repo, "test");
		self::assertSame("5.49.0", $latest->tag);
		self::assertFalse($latest->prerelease);

		$beta = GitHubRelease::fetchLatest($http, $repo, "test", includePrereleases: true);
		self::assertSame("5.50.0", $beta->tag, "drafts are skipped, prereleases are offered on non-stable channels");
		self::assertTrue($beta->prerelease);
		self::assertSame("beta", $beta->toUpdateInfo()->channel);
	}

	public function testAReleaseWithAnUnexpectedTagIsSkippedOnPrereleaseChannels() : void{
		$odd = ["tag_name" => "nightly-2026-11-28", "draft" => false, "prerelease" => true, "assets" => []];
		$stable = ["tag_name" => "5.49.0", "draft" => false, "prerelease" => false, "assets" => []];
		$http = new FakeReleaseHttp([
			"https://api.github.com/repos/PocketMine-Fenix/PocketMine-Fenix/releases?per_page=20" => json_encode([$odd, $stable], JSON_THROW_ON_ERROR),
		]);
		self::assertSame("5.49.0", GitHubRelease::fetchLatest($http, "https://github.com/PocketMine-Fenix/PocketMine-Fenix", "test", includePrereleases: true)->tag);
	}

	public function testOnlyHttpsGitHubHostsAreAllowed() : void{
		CurlReleaseHttp::checkUrl(self::API_URL);
		CurlReleaseHttp::checkUrl(self::ASSET_URL);
		CurlReleaseHttp::checkUrl("https://release-assets.githubusercontent.com/github-production-release-asset/1/2?x=y");
		foreach([
			"http://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/download/5.49.0/PocketMine-Fenix.phar",
			"https://github.com.evil.example/PocketMine-Fenix.phar",
			"https://evil.example/PocketMine-Fenix.phar",
			"https://user:pass@github.com/x",
			"https://github.com:8443/x",
			"ftp://github.com/x",
		] as $url){
			try{
				CurlReleaseHttp::checkUrl($url);
				self::fail("$url should have been rejected");
			}catch(UpdateException){
				//expected
			}
		}
	}

	public function testRateLimitIsExplained() : void{
		foreach([403, 429] as $status){
			self::assertStringContainsString("rate limit", CurlReleaseHttp::statusError($status, self::API_URL));
		}
		//an asset download refused by the CDN, or another status, is reported as it is
		self::assertSame("HTTP 403 from github.com", CurlReleaseHttp::statusError(403, self::ASSET_URL));
		self::assertSame("HTTP 500 from api.github.com", CurlReleaseHttp::statusError(500, self::API_URL));
	}
}

/**
 * Serves fixed responses from memory and records which URLs were requested.
 */
final class FakeReleaseHttp implements ReleaseHttp{
	/** @var string[] */
	public array $requested = [];

	/**
	 * @param string[] $responses url => body
	 * @phpstan-param array<string, string> $responses
	 */
	public function __construct(
		private array $responses
	){}

	public int $downloads = 0;

	public function get(string $url, array $headers, int $timeoutSeconds, int $maxBytes) : string{
		CurlReleaseHttp::checkUrl($url);
		$this->requested[] = $url;
		if(!isset($this->responses[$url])){
			throw new UpdateException("HTTP 404 from fake server");
		}
		return $this->responses[$url];
	}

	public function download(string $url, $handle, int $timeoutSeconds, int $maxBytes) : string{
		$this->downloads++;
		$body = $this->get($url, [], $timeoutSeconds, $maxBytes);
		if(fwrite($handle, $body) !== strlen($body)){
			throw new UpdateException("fake write failed");
		}
		return hash("sha256", $body);
	}
}
