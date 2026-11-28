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

namespace pocketmine\console;

use pocketmine\command\CommandSender;
use pocketmine\utils\TextFormat;
use pocketmine\utils\Utils;
use function count;
use function implode;
use function is_string;
use function ksort;
use function max;
use function min;
use const SORT_NATURAL;

/**
 * Multiversion lines that PocketMine-Fenix adds to the output of /status and /version.
 * Kept here so the upstream command classes only need a one-line hook.
 *
 * @internal
 */
final class FenixCommandInfo{

	private function __construct(){
		//NOOP
	}

	private static function getLanguage(CommandSender $sender) : FenixLanguage{
		return new FenixLanguage($sender->getLanguage()->getLang());
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function getStatusLines(CommandSender $sender) : array{
		$server = $sender->getServer();
		$lang = self::getLanguage($sender);
		$lines = [];

		$onlinePlayers = $server->getOnlinePlayers();
		$lines[] = TextFormat::GOLD . $lang->get("pocketmine.fenix.command.status.players", [
			"online" => TextFormat::RED . count($onlinePlayers) . TextFormat::GOLD,
			"max" => TextFormat::RED . $server->getMaxPlayers() . TextFormat::GOLD
		]);

		$clientVersions = [];
		foreach($onlinePlayers as $onlinePlayer){
			$extraData = $onlinePlayer->getNetworkSession()->getPlayerInfo()?->getExtraData();
			$gameVersion = isset($extraData["GameVersion"]) && is_string($extraData["GameVersion"]) ? $extraData["GameVersion"] : "?";
			$clientVersions[$gameVersion] = ($clientVersions[$gameVersion] ?? 0) + 1;
		}
		if(count($clientVersions) > 0){
			ksort($clientVersions, SORT_NATURAL);
			$parts = [];
			foreach(Utils::stringifyKeys($clientVersions) as $clientVersion => $playerCount){
				$parts[] = TextFormat::AQUA . $clientVersion . TextFormat::RESET . " x" . $playerCount;
			}
			$lines[] = TextFormat::GOLD . $lang->get("pocketmine.fenix.command.status.clientVersions", ["versions" => TextFormat::RESET . implode(", ", $parts)]);
		}

		$accepted = $server->getAcceptedProtocols();
		$lines[] = TextFormat::GOLD . $lang->get("pocketmine.fenix.command.status.minecraftVersions", [
			"versions" => TextFormat::AQUA . SupportedVersions::describeRange($accepted) . TextFormat::GOLD,
			"count" => count($accepted)
		]);

		return $lines;
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function getVersionLines(CommandSender $sender) : array{
		$accepted = $sender->getServer()->getAcceptedProtocols();
		if(count($accepted) === 0){
			return [];
		}
		return [self::getLanguage($sender)->get("pocketmine.fenix.command.version.minecraftVersions", [
			"versions" => TextFormat::GREEN . SupportedVersions::describeRange($accepted) . TextFormat::RESET,
			"count" => count($accepted),
			"minProtocol" => min($accepted),
			"maxProtocol" => max($accepted),
		])];
	}
}
