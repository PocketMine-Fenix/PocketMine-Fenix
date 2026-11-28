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

namespace pocketmine\fenix\player;

use pocketmine\fenix\updater\GitHubUpdateChecker;
use pocketmine\network\mcpe\protocol\types\DeviceOS;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat;
use pocketmine\VersionInfo;
use function intdiv;
use function is_int;
use function is_string;
use function microtime;
use function sprintf;

/**
 * PocketMine-Fenix: logs which client version/device each player connects with, how long each session lasted,
 * and tells operators about available updates when they join.
 */
final class PlayerSessionTracker{
	/** @phpstan-var \WeakMap<Player, float>|null */
	private static ?\WeakMap $firstSpawnTimes = null;

	private function __construct(){
		//NOOP
	}

	/** @phpstan-return \WeakMap<Player, float> */
	private static function times() : \WeakMap{
		/** @phpstan-var \WeakMap<Player, float> $map */
		$map = self::$firstSpawnTimes ??= new \WeakMap();
		return $map;
	}

	private static function logger(Player $player) : \Logger{
		return new \PrefixedLogger($player->getServer()->getLogger(), "Player: " . $player->getName());
	}

	public static function onFirstSpawn(Player $player) : void{
		self::times()[$player] = microtime(true);

		$session = $player->getNetworkSession();
		$extraData = $session->getPlayerInfo()?->getExtraData() ?? [];
		$gameVersion = isset($extraData["GameVersion"]) && is_string($extraData["GameVersion"]) ? $extraData["GameVersion"] : "unknown";
		$deviceOs = isset($extraData["DeviceOS"]) && is_int($extraData["DeviceOS"]) ? self::deviceOsToString($extraData["DeviceOS"]) : "Unknown";
		self::logger($player)->info("Connected with Minecraft $gameVersion (protocol " . $session->getProtocolId() . ") on $deviceOs");

		$updater = $player->getServer()->getUpdater();
		if(
			$updater instanceof GitHubUpdateChecker &&
			$player->hasPermission(GitHubUpdateChecker::PERMISSION_UPDATEPM) &&
			$player->getServer()->getConfigGroup()->getPropertyBool(GitHubUpdateChecker::CONFIG_NOTIFY_OPS_ON_JOIN, true)
		){
			$updateInfo = $updater->getUpdateInfo();
			if($updateInfo !== null){
				$player->sendMessage(TextFormat::GOLD . VersionInfo::NAME . " " . TextFormat::AQUA . $updateInfo->base_version . TextFormat::GOLD . " is available! Use " . TextFormat::AQUA . "/updatepm" . TextFormat::GOLD . " to update, then restart the server.");
			}
		}
	}

	public static function onQuit(Player $player) : void{
		$times = self::times();
		if(!isset($times[$player])){
			return;
		}
		$sessionSeconds = (int) (microtime(true) - $times[$player]);
		unset($times[$player]);
		self::logger($player)->info(sprintf("Session length: %d min %d sec", intdiv($sessionSeconds, 60), $sessionSeconds % 60));
	}

	private static function deviceOsToString(int $deviceOs) : string{
		return match($deviceOs){
			DeviceOS::ANDROID => "Android",
			DeviceOS::IOS => "iOS",
			DeviceOS::OSX => "macOS",
			DeviceOS::AMAZON => "Amazon",
			DeviceOS::GEAR_VR => "Gear VR",
			DeviceOS::HOLOLENS => "HoloLens",
			DeviceOS::WINDOWS_10 => "Windows (UWP)",
			DeviceOS::WIN32 => "Windows (desktop, Win32/GDK)",
			DeviceOS::DEDICATED => "Dedicated server",
			DeviceOS::TVOS => "tvOS",
			DeviceOS::PLAYSTATION => "PlayStation",
			DeviceOS::NINTENDO => "Nintendo",
			DeviceOS::XBOX => "Xbox",
			DeviceOS::WINDOWS_PHONE => "Windows Phone",
			DeviceOS::LINUX => "Linux",
			default => "Unknown device ($deviceOs)",
		};
	}
}
