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

namespace pocketmine\fenix\command;

use pocketmine\command\CommandSender;
use pocketmine\command\defaults\VanillaCommand;
use pocketmine\fenix\updater\GitHubUpdateChecker;
use pocketmine\updater\UpdateInfo;
use pocketmine\utils\TextFormat;
use pocketmine\utils\VersionString;
use pocketmine\VersionInfo;
use function explode;
use function preg_replace;
use function trim;

/**
 * PocketMine-Fenix: /whatsnew shows the release notes of the latest GitHub release.
 */
final class WhatsNewCommand extends VanillaCommand{
	private const MAX_LINES = 25;

	public function __construct(){
		parent::__construct(
			"whatsnew",
			"Shows the release notes of the latest PocketMine-Fenix release",
			"/whatsnew",
			["changelog"]
		);
		$this->setPermission(GitHubUpdateChecker::PERMISSION_WHATSNEW);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(!$this->testPermission($sender)){
			return true;
		}
		$updater = $sender->getServer()->getUpdater();
		if(!$updater instanceof GitHubUpdateChecker){
			$sender->sendMessage(TextFormat::RED . "Release notes are not available on this server.");
			return true;
		}
		$release = $updater->getLatestKnown();
		if($release === null){
			$updater->doCheck(); //kick off an async check for next time
			$sender->sendMessage(TextFormat::YELLOW . "No release information available yet. Try again in a few seconds.");
			return true;
		}
		$info = $release->info;

		$sender->sendMessage(TextFormat::GOLD . "--- " . VersionInfo::NAME . " " . TextFormat::AQUA . $info->base_version . TextFormat::GOLD . " ---");
		if(self::isRunningOrNewer($info)){
			$sender->sendMessage(TextFormat::GREEN . "You are running this version or a newer one.");
		}else{
			$sender->sendMessage(TextFormat::YELLOW . "This version is newer than yours - use /updatepm to update.");
		}

		$body = trim((string) preg_replace("/!\[[^\]]*\]\([^)]*\)/", "", $release->body)); //strip images
		$body = (string) preg_replace("/\[([^\]]*)\]\([^)]*\)/", "$1", $body); //links -> text
		if($body === ""){
			$body = "(no release notes provided)";
		}
		$lines = 0;
		foreach(explode("\n", $body, 100) as $line){
			$trimmed = trim($line);
			if($trimmed === ""){
				continue;
			}
			$sender->sendMessage(TextFormat::GRAY . $trimmed);
			if(++$lines >= self::MAX_LINES){
				$sender->sendMessage(TextFormat::GRAY . "... full notes: " . TextFormat::AQUA . $info->details_url);
				return true;
			}
		}
		$sender->sendMessage(TextFormat::GRAY . "Details: " . TextFormat::AQUA . $info->details_url);

		return true;
	}

	private static function isRunningOrNewer(UpdateInfo $info) : bool{
		try{
			//compare() > 0 means the target ($info) is newer than the running build
			return VersionInfo::VERSION()->compare(new VersionString($info->base_version)) <= 0;
		}catch(\InvalidArgumentException){
			return false;
		}
	}
}
