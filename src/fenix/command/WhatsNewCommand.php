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

namespace pocketmine\fenix\command;

use pocketmine\command\CommandSender;
use pocketmine\command\defaults\VanillaCommand;
use pocketmine\fenix\updater\GitHubUpdateChecker;
use pocketmine\utils\TextFormat;
use pocketmine\VersionInfo;
use pocketmine\YmlServerProperties;
use function explode;
use function preg_replace;
use function spl_object_id;
use function time;
use function trim;

/**
 * PocketMine-Fenix: /whatsnew shows the release notes of the latest GitHub release.
 */
final class WhatsNewCommand extends VanillaCommand{
	private const MAX_LINES = 25;
	private const SENDER_COOLDOWN_SECONDS = 10;
	private const CHECK_COOLDOWN_SECONDS = 60;

	/** @var int[] spl_object_id(sender) => time of last use */
	private static array $lastUse = [];
	private static int $lastCheckRequest = 0;

	public function __construct(){
		parent::__construct(
			"whatsnew",
			"Shows the release notes of the latest PocketMine-Fenix release",
			"/whatsnew"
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
		$now = time();
		$senderId = spl_object_id($sender);
		if(isset(self::$lastUse[$senderId]) && $now - self::$lastUse[$senderId] < self::SENDER_COOLDOWN_SECONDS){
			$sender->sendMessage(TextFormat::YELLOW . "Please wait a few seconds before using /whatsnew again.");
			return true;
		}
		self::$lastUse[$senderId] = $now;

		$release = $updater->getLatestKnown();
		if($release === null){
			//at most one extra GitHub API request per minute, however many players ask
			$checksEnabled = $sender->getServer()->getConfigGroup()->getPropertyBool(YmlServerProperties::AUTO_UPDATER_ENABLED, true);
			if($checksEnabled && $now - self::$lastCheckRequest >= self::CHECK_COOLDOWN_SECONDS){
				self::$lastCheckRequest = $now;
				$updater->doCheck();
			}
			$sender->sendMessage(TextFormat::YELLOW . ($checksEnabled ? "No release information available yet. Try again in a minute." : "Update checks are disabled (auto-updater.enabled in pocketmine.yml)."));
			return true;
		}
		$sender->sendMessage(TextFormat::GOLD . "--- " . VersionInfo::NAME . " " . TextFormat::AQUA . $release->tag . TextFormat::GOLD . " ---");
		if(!GitHubUpdateChecker::isNewerThanRunning($release->tag)){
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
				$sender->sendMessage(TextFormat::GRAY . "... full notes: " . TextFormat::AQUA . $release->htmlUrl);
				return true;
			}
		}
		$sender->sendMessage(TextFormat::GRAY . "Details: " . TextFormat::AQUA . $release->htmlUrl);

		return true;
	}
}
