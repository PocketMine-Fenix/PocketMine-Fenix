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
use pocketmine\fenix\updater\RunningPhar;
use pocketmine\fenix\updater\SelfUpdateTask;
use pocketmine\utils\TextFormat;
use function time;

/**
 * PocketMine-Fenix: /updatepm downloads the latest GitHub release and swaps it in for the next restart.
 */
final class UpdatePmCommand extends VanillaCommand{
	/** Seconds after which a lost update task no longer blocks /updatepm. */
	private const STUCK_AFTER_SECONDS = 900;

	private static ?int $startedAt = null;

	public function __construct(){
		parent::__construct(
			"updatepm",
			"Updates PocketMine-Fenix to the latest GitHub release",
			"/updatepm",
			["upm", "selfupdate"]
		);
		$this->setPermission(GitHubUpdateChecker::PERMISSION_UPDATEPM);
	}

	public static function setInProgress(bool $inProgress) : void{
		self::$startedAt = $inProgress ? time() : null;
	}

	private static function isInProgress() : bool{
		return self::$startedAt !== null && time() - self::$startedAt < self::STUCK_AFTER_SECONDS;
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(!$this->testPermission($sender)){
			return true;
		}
		$currentPhar = RunningPhar::installedPath();
		if($currentPhar === null){
			$sender->sendMessage(TextFormat::RED . "Self-update is only available when running from a PocketMine-Fenix.phar build.");
			return true;
		}
		if(self::isInProgress()){
			$sender->sendMessage(TextFormat::YELLOW . "An update check is already in progress.");
			return true;
		}
		self::setInProgress(true);
		$sender->sendMessage("Checking for updates and downloading if available...");

		$sender->getServer()->getAsyncPool()->submitTask(new SelfUpdateTask($sender, $currentPhar));

		return true;
	}
}
