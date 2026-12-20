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

use pocketmine\fenix\FenixVersion;
use pocketmine\Server;
use pocketmine\ServerConfigGroup;
use pocketmine\updater\UpdateChecker;
use pocketmine\updater\UpdateInfo;
use pocketmine\utils\VersionString;
use pocketmine\VersionInfo;
use pocketmine\YmlServerProperties;
use function array_key_last;
use function date;
use function in_array;
use function is_array;
use function is_string;
use function strtolower;
use function time;
use function trim;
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
	/** Release whose background download finished (or is running), so it is not started again every check. */
	private ?string $predownloadedTag = null;
	/** Release already installed in the phar file, waiting for a restart; reported once. */
	private ?string $restartNoticeFor = null;

	public function __construct(Server $server){
		$this->fenixLogger = new \PrefixedLogger($server->getLogger(), "Update Checker");
		$installed = RunningPhar::installedPath();
		if($installed !== null && ($removed = (new PendingUpdate($installed))->removeLeftovers()) > 0){
			$this->fenixLogger->debug("Removed $removed copies of the previous version left over by the last update");
		}
		parent::__construct($server, "api.github.com");
	}

	/**
	 * Reads an auto-updater switch. A pocketmine.yml value is a boolean, but a command-line value
	 * (`--auto-updater.enabled=false`) is the string getopt() returns, which upstream's getPropertyBool() turns into
	 * true. Here "0", "false", "off" and "no" (any case) mean off; anything else is read the way upstream reads it.
	 * An option given more than once on the command line comes back from getopt() as an array: the last one wins.
	 */
	public static function isSwitchOn(ServerConfigGroup $config, string $key, bool $default) : bool{
		$value = $config->getProperty($key, $default);
		if(is_array($value)){
			$value = $value === [] ? $default : $value[array_key_last($value)];
		}
		if(is_string($value) && in_array(strtolower(trim($value)), ["0", "false", "off", "no"], true)){
			return false;
		}
		return (bool) $value;
	}

	/** auto-updater.enabled: whether automatic update checks may contact GitHub. */
	public static function checksEnabledIn(ServerConfigGroup $config) : bool{
		return self::isSwitchOn($config, YmlServerProperties::AUTO_UPDATER_ENABLED, true);
	}

	/** auto-updater.auto-download: whether a new release is downloaded in the background. */
	public static function autoDownloadEnabled(ServerConfigGroup $config) : bool{
		return self::isSwitchOn($config, self::CONFIG_AUTO_DOWNLOAD, false);
	}

	/** auto-updater.notify-ops-on-join: whether operators are told about an update when they join. */
	public static function notifyOpsOnJoin(ServerConfigGroup $config) : bool{
		return self::isSwitchOn($config, self::CONFIG_NOTIFY_OPS_ON_JOIN, true);
	}

	/**
	 * Whether automatic update checks may contact GitHub (auto-updater.enabled).
	 */
	public function checksEnabled() : bool{
		return self::checksEnabledIn($this->server->getConfigGroup());
	}

	public function doCheck() : void{
		//upstream's constructor calls this when getPropertyBool() says enabled, which a command-line "false" also does
		if(!$this->checksEnabled()){
			$this->fenixLogger->debug("Update checks are disabled (auto-updater.enabled)");
			return;
		}
		$this->fenixLogger->debug("Checking for updates from GitHub Releases");
		$this->server->getAsyncPool()->submitTask(new GitHubReleaseCheckTask($this, $this->getChannel() !== "stable", RunningPhar::installedPath() ?? ""));
	}

	/**
	 * The GitHub Releases API URL that is queried (upstream's UpdateChecker reports its update API host here).
	 */
	public function getEndpoint() : string{
		return GitHubRelease::latestApiUrl(VersionInfo::GITHUB_URL);
	}

	/**
	 * Called every server tick. Schedules periodic re-checks according to auto-updater.check-interval-minutes
	 * (0 disables them).
	 */
	public function tick() : void{
		if(!$this->checksEnabled()){
			return;
		}
		$intervalMinutes = $this->server->getConfigGroup()->getPropertyInt(self::CONFIG_CHECK_INTERVAL_MINUTES, 60);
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
	public function onReleaseFetched(GitHubRelease $release, ?string $installedRelease = null) : void{
		$this->latestKnown = $release;
		if($installedRelease !== null && $installedRelease === $release->tag && self::isNewerThanRunning($release->tag)){
			//an earlier /updatepm already put this release in place: nothing to download or announce
			$this->updateInfo = null;
			if($this->restartNoticeFor !== $release->tag){
				$this->restartNoticeFor = $release->tag;
				$this->fenixLogger->notice("Release " . $release->tag . " is installed; restart the server to apply it");
			}
			return;
		}
		$this->checkUpdateCallback($release->toUpdateInfo());
		if($this->hasUpdate() && self::autoDownloadEnabled($this->server->getConfigGroup())){
			$this->preDownloadLatest($release);
		}
	}

	/**
	 * @internal Called by AutoUpdateDownloadTask.
	 */
	public function onPredownloadFinished(string $tag, ?string $error, ?string $installedRelease = null) : void{
		if($error !== null){
			$this->predownloadedTag = null; //try again at the next check
			$this->fenixLogger->warning("Background download of release $tag failed: $error");
		}elseif($installedRelease !== null){
			$this->fenixLogger->info("Release $tag was not downloaded: the installed PocketMine-Fenix.phar already has release $installedRelease.");
		}else{
			$this->fenixLogger->info("Release $tag was downloaded and verified; run /updatepm to install it.");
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
		if($currentPhar === null || $this->predownloadedTag === $release->tag){
			return; //running from source, or already downloaded/downloading (checked in the worker, not here)
		}
		$task = AutoUpdateDownloadTask::forRelease($this, $release, $currentPhar);
		if($task === null){
			return; //no phar asset or no digest: nothing that could be installed
		}
		$this->predownloadedTag = $release->tag;
		$this->fenixLogger->info("Downloading release " . $release->tag . " in the background...");
		$this->server->getAsyncPool()->submitTask($task);
	}
}
