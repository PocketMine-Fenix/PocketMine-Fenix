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

use pocketmine\command\CommandSender;
use pocketmine\fenix\command\UpdatePmCommand;
use pocketmine\scheduler\AsyncTask;
use pocketmine\utils\TextFormat;
use pocketmine\VersionInfo;
use function basename;

/**
 * PocketMine-Fenix: /updatepm - downloads and verifies the latest release, then swaps it in for the next restart.
 */
final class SelfUpdateTask extends AsyncTask{
	private const TLS_KEY_SENDER = "sender";

	private string $error = "";
	private bool $alreadyLatest = false;
	private string $newVersion = "";

	public function __construct(
		CommandSender $sender,
		private string $installedPhar
	){
		$this->storeLocal(self::TLS_KEY_SENDER, $sender);
	}

	public function onRun() : void{
		try{
			$http = new CurlReleaseHttp(GitHubReleaseCheckTask::userAgent());
			$release = GitHubRelease::fetchLatest($http, VersionInfo::GITHUB_URL, GitHubReleaseCheckTask::userAgent());
			if(!GitHubUpdateChecker::isNewerThanRunning($release->tag)){
				$this->alreadyLatest = true;
				return;
			}
			$this->newVersion = $release->tag;
			(new PendingUpdate($this->installedPhar))->install(new ReleaseDownloader($http), $release);
		}catch(UpdateException $e){
			$this->error = $e->getMessage();
		}
	}

	public function onError() : void{
		UpdatePmCommand::setInProgress(false);
		/** @var CommandSender $sender */
		$sender = $this->fetchLocal(self::TLS_KEY_SENDER);
		$sender->sendMessage(TextFormat::RED . "Update failed: the update task crashed. Nothing was replaced; see the server log.");
	}

	public function onCompletion() : void{
		/** @var CommandSender $sender */
		$sender = $this->fetchLocal(self::TLS_KEY_SENDER);
		UpdatePmCommand::setInProgress(false);

		if($this->error !== ""){
			$sender->sendMessage(TextFormat::RED . "Update failed: " . $this->error);
			$pending = new PendingUpdate($this->installedPhar);
			if($this->newVersion !== "" && $pending->hasPendingFile()){
				$sender->sendMessage(TextFormat::YELLOW . "A verified download is waiting as " . TextFormat::AQUA . basename($pending->pendingPath()) . TextFormat::YELLOW . ": stop the server and put it in place of " . basename($pending->installedPath()) . ".");
			}
			return;
		}
		if($this->alreadyLatest){
			$sender->sendMessage(TextFormat::GREEN . "You are already running the latest version of " . VersionInfo::NAME . ".");
			return;
		}

		$pending = new PendingUpdate($this->installedPhar);
		$sender->sendMessage(TextFormat::GREEN . "Downloaded and verified " . VersionInfo::NAME . " " . $this->newVersion . ".");
		$sender->sendMessage(TextFormat::YELLOW . "Restart the server to apply the update. The previous version is kept as " . basename($pending->previousPath()) . " until the new one has started once.");
	}
}
