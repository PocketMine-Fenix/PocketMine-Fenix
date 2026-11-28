<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\fenix\updater;

use Phar;
use pocketmine\Server;
use pocketmine\updater\UpdateChecker;
use pocketmine\updater\UpdateInfo;
use pocketmine\utils\VersionString;
use pocketmine\VersionInfo;
use pocketmine\YmlServerProperties;
use function basename;
use function date;
use function dirname;
use function is_file;
use function strtolower;
use function time;
use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;

/**
 * PocketMine-Fenix: update checker that reads this project's GitHub Releases instead of the upstream update API.
 * Adds periodic re-checks, optional background pre-downloads (used by /updatepm) and release notes (/whatsnew).
 */
class GitHubUpdateChecker extends UpdateChecker{
	public const PERMISSION_UPDATEPM = "pocketmine.command.updatepm";
	public const PERMISSION_WHATSNEW = "pocketmine.command.whatsnew";

	public const CONFIG_NOTIFY_OPS_ON_JOIN = "auto-updater.notify-ops-on-join";
	public const CONFIG_CHECK_INTERVAL_MINUTES = "auto-updater.check-interval-minutes";
	public const CONFIG_AUTO_DOWNLOAD = "auto-updater.auto-download";

	private \Logger $fenixLogger;
	private ?ReleaseInfo $latestKnown = null;
	private int $nextCheckTime = PHP_INT_MAX;

	public function __construct(Server $server){
		$this->fenixLogger = new \PrefixedLogger($server->getLogger(), "Update Checker");
		parent::__construct($server, "api.github.com");
	}

	public function doCheck() : void{
		$this->fenixLogger->debug("Checking for updates from GitHub Releases");
		$this->server->getAsyncPool()->submitTask(new GitHubReleaseCheckTask($this));
	}

	/**
	 * Called every server tick. Schedules periodic re-checks according to auto-updater.check-interval-minutes
	 * (0 disables them).
	 */
	public function tick() : void{
		$config = $this->server->getConfigGroup();
		if(!$config->getPropertyBool(YmlServerProperties::AUTO_UPDATER_ENABLED, true)){
			return;
		}
		$intervalMinutes = $config->getPropertyInt(self::CONFIG_CHECK_INTERVAL_MINUTES, 60);
		if($intervalMinutes <= 0){
			return;
		}
		if($this->nextCheckTime === PHP_INT_MAX){
			//first tick: schedule the next check relative to the startup check that already ran
			$this->nextCheckTime = time() + $intervalMinutes * 60;
			return;
		}
		if(time() >= $this->nextCheckTime){
			$this->nextCheckTime = time() + $intervalMinutes * 60;
			$this->doCheck();
		}
	}

	/**
	 * @internal Called by GitHubReleaseCheckTask.
	 */
	public function onReleaseFetched(ReleaseInfo $release) : void{
		$this->latestKnown = $release;
		$this->checkUpdateCallback($release->info);
		if($this->hasUpdate() && $this->server->getConfigGroup()->getPropertyBool(self::CONFIG_AUTO_DOWNLOAD, false)){
			$this->preDownloadLatest($release->info);
		}
	}

	/**
	 * Returns the latest known release, regardless of whether it is newer than the running version.
	 * Null until the first check completes.
	 */
	public function getLatestKnown() : ?ReleaseInfo{
		return $this->latestKnown;
	}

	public function showConsoleUpdate() : void{
		if($this->updateInfo === null){
			return;
		}
		$messages = [
			"Your version of " . $this->server->getName() . " is out of date. Version " . $this->updateInfo->base_version . " was released on " . date("D M j h:i:s Y", $this->updateInfo->date),
			"Details: " . $this->updateInfo->details_url
		];
		if($this->updateInfo->download_url !== ""){
			$messages[] = "Download: " . $this->updateInfo->download_url;
		}
		$messages[] = "Run /updatepm to download it, then restart the server.";
		$this->printConsoleMessage($messages, \LogLevel::WARNING);
	}

	protected function checkUpdate(UpdateInfo $updateInfo) : void{
		try{
			$newVersion = new VersionString($updateInfo->base_version, $updateInfo->is_dev, $updateInfo->build);
		}catch(\InvalidArgumentException $e){
			$this->fenixLogger->debug("Assuming no update because \"" . $e->getMessage() . "\"");
			return;
		}

		if($this->getChannel() === "stable" && strtolower($updateInfo->channel) !== "stable"){
			$this->fenixLogger->debug("A prerelease ($newVersion) is available but preferred-channel is stable");
			return;
		}

		//compare() returns > 0 when $newVersion (the target) is newer than the running version
		if(VersionInfo::VERSION()->compare($newVersion) > 0){
			$this->updateInfo = $updateInfo;
		}else{
			$this->fenixLogger->debug("Latest release (" . $newVersion->getFullVersion() . ") is not newer than the running version, not showing notification");
		}
	}

	private function preDownloadLatest(UpdateInfo $updateInfo) : void{
		$currentPhar = Phar::running(false);
		if($currentPhar === "" || $updateInfo->download_url === ""){
			return;
		}
		$targetPath = self::pendingPharPath($currentPhar);
		if(is_file($targetPath)){
			return; //already pre-downloaded (or a leftover - /updatepm validates it)
		}
		$this->fenixLogger->info("Pre-downloading update " . $updateInfo->base_version . " in background...");
		$this->server->getAsyncPool()->submitTask(new AutoUpdateDownloadTask(
			$this->fenixLogger,
			$updateInfo->download_url,
			$updateInfo->base_version,
			$targetPath
		));
	}

	/**
	 * Returns where a downloaded update for the given running PHAR is stored until it is swapped in.
	 */
	public static function pendingPharPath(string $currentPhar) : string{
		return dirname($currentPhar) . DIRECTORY_SEPARATOR . basename($currentPhar, ".phar") . ".phar.new";
	}
}
