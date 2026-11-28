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

use pocketmine\fenix\FenixVersion;
use pocketmine\Server;
use pocketmine\updater\UpdateChecker;
use pocketmine\updater\UpdateInfo;
use pocketmine\utils\VersionString;
use pocketmine\VersionInfo;
use pocketmine\YmlServerProperties;
use function date;
use function strtolower;
use function time;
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
	private ?GitHubRelease $latestKnown = null;
	private int $nextCheckTime = PHP_INT_MAX;
	private bool $ticked = false;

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
		if(!$this->ticked){
			$this->ticked = true;
			$this->onFirstTick();
		}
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
	public function onReleaseFetched(GitHubRelease $release) : void{
		$this->latestKnown = $release;
		$this->checkUpdateCallback($release->toUpdateInfo());
		if($this->hasUpdate() && $this->server->getConfigGroup()->getPropertyBool(self::CONFIG_AUTO_DOWNLOAD, false)){
			$this->preDownloadLatest($release);
		}
	}

	/**
	 * Returns the latest known release, regardless of whether it is newer than the running version.
	 * Null until the first check completes.
	 */
	public function getLatestKnown() : ?GitHubRelease{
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

		if(self::isNewerThanRunning($updateInfo->base_version)){
			$this->updateInfo = $updateInfo;
		}else{
			$this->fenixLogger->debug("Latest release (" . $newVersion->getFullVersion() . ") is not newer than the running version, not showing notification");
		}
	}

	/**
	 * The server is ticking, so this version started successfully: the backup kept by /updatepm can go.
	 */
	private function onFirstTick() : void{
		$currentPhar = RunningPhar::installedPath();
		if($currentPhar !== null && (new PendingUpdate($currentPhar))->removePreviousAfterSuccessfulStart()){
			$this->fenixLogger->info("Started successfully after an update; removed the previous version's backup");
		}
	}

	/**
	 * Whether a release tag is newer than the running PocketMine-Fenix release (FenixVersion, not upstream's
	 * VersionInfo, so Fenix-only releases are offered too).
	 */
	public static function isNewerThanRunning(string $tag) : bool{
		try{
			//compare() returns > 0 when the argument is newer
			return FenixVersion::version()->compare(new VersionString($tag)) > 0;
		}catch(\InvalidArgumentException){
			return false;
		}
	}

	private function preDownloadLatest(GitHubRelease $release) : void{
		$currentPhar = RunningPhar::installedPath();
		if($currentPhar === null || $release->pharUrl === null){
			return;
		}
		$pending = new PendingUpdate($currentPhar);
		if($pending->isPendingRelease($release)){
			return;
		}
		$this->fenixLogger->info("Downloading release " . $release->tag . " in the background...");
		$this->server->getAsyncPool()->submitTask(new AutoUpdateDownloadTask($this->fenixLogger, $release, $currentPhar));
	}
}
