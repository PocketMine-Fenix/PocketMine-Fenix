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

use pocketmine\command\CommandSender;
use pocketmine\fenix\command\UpdatePmCommand;
use pocketmine\scheduler\AsyncTask;
use pocketmine\utils\TextFormat;
use pocketmine\VersionInfo;
use function basename;

/**
 * PocketMine-Fenix: /updatepm - downloads and verifies the latest release and puts it in place of the installed phar;
 * it takes effect at the next start.
 */
final class SelfUpdateTask extends AsyncTask{
	private const TLS_KEY_SENDER = "sender";

	private const OUTCOME_FAILED = "failed";
	private const OUTCOME_LATEST = "latest";

	private string $error = "";
	private string $outcome = self::OUTCOME_FAILED;
	private string $newVersion = "";

	public function __construct(
		CommandSender $sender,
		private string $installedPhar,
		private bool $includePrereleases = false,
		private string $githubUrl = VersionInfo::GITHUB_URL
	){
		$this->storeLocal(self::TLS_KEY_SENDER, $sender);
	}

	public function onRun() : void{
		try{
			$http = new CurlReleaseHttp(GitHubReleaseCheckTask::userAgent());
			$release = GitHubRelease::fetchLatest($http, $this->githubUrl, GitHubReleaseCheckTask::userAgent(), $this->includePrereleases);
			if(!GitHubUpdateChecker::isNewerThanRunning($release->tag)){
				$this->outcome = self::OUTCOME_LATEST;
				return;
			}
			$this->newVersion = $release->tag;
			$this->outcome = (new PendingUpdate($this->installedPhar))->install(new ReleaseDownloader($http), $release);
		}catch(UpdateException $e){
			$this->outcome = self::OUTCOME_FAILED;
			$this->error = $e->getMessage();
		}
	}

	public function onError() : void{
		UpdatePmCommand::setInProgress(false);
		/** @var CommandSender $sender */
		$sender = $this->fetchLocal(self::TLS_KEY_SENDER);
		$sender->sendMessage(TextFormat::RED . "Update failed: the update task crashed. See the server log.");
	}

	public function onCompletion() : void{
		/** @var CommandSender $sender */
		$sender = $this->fetchLocal(self::TLS_KEY_SENDER);
		UpdatePmCommand::setInProgress(false);
		$pending = new PendingUpdate($this->installedPhar);

		switch($this->outcome){
			case self::OUTCOME_LATEST:
				$sender->sendMessage(TextFormat::GREEN . "You are already running the latest version of " . VersionInfo::NAME . ".");
				return;
			case PendingUpdate::ALREADY_INSTALLED:
				$sender->sendMessage(TextFormat::YELLOW . VersionInfo::NAME . " " . $this->newVersion . " is already installed. Restart the server to apply it.");
				return;
			case PendingUpdate::INSTALLED:
				$sender->sendMessage(TextFormat::GREEN . "Installed " . VersionInfo::NAME . " " . $this->newVersion . " (downloaded from GitHub and verified).");
				$sender->sendMessage(TextFormat::YELLOW . "Restart the server to apply it. The previous version is kept as " . basename($pending->previousPath()) . "; to roll back, stop the server and put that file back in place of " . basename($pending->installedPath()) . ".");
				return;
			default:
				$sender->sendMessage(TextFormat::RED . "Update failed: " . $this->error);
				if($this->newVersion !== "" && $pending->hasPendingFile()){
					$sender->sendMessage(TextFormat::YELLOW . "A verified download is waiting as " . TextFormat::AQUA . basename($pending->pendingPath()) . TextFormat::YELLOW . ": stop the server and put it in place of " . basename($pending->installedPath()) . ".");
				}
		}
	}
}
