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

namespace pocketmine\fenix\network;

use pocketmine\command\CommandSender;
use pocketmine\fenix\FenixVersion;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use pocketmine\utils\Utils;
use function count;
use function implode;
use function is_string;
use function ksort;
use function min;
use function sprintf;
use const SORT_NATURAL;

/**
 * PocketMine-Fenix: human-readable information about the multi-version support of the server
 * (startup log, --version, /version, /status and the server list tag).
 */
final class MultiversionInfo{
	public const CONFIG_QUERY_TAG = "network.query-multiversion-tag";

	private function __construct(){
		//NOOP
	}

	public static function describe() : string{
		return FenixVersion::describe() . "\n" . sprintf(
			"Multi-version support: accepting client protocols from %d up to %d (%d versions supported)",
			min(ProtocolInfo::ACCEPTED_PROTOCOL),
			ProtocolInfo::CURRENT_PROTOCOL,
			count(ProtocolInfo::ACCEPTED_PROTOCOL)
		);
	}

	/**
	 * Appends a " [MV]" tag to the server name shown in the server list, unless disabled in pocketmine.yml.
	 */
	public static function applyServerListTag(Server $server, string $name) : string{
		if(count(ProtocolInfo::ACCEPTED_PROTOCOL) > 1 && $server->getConfigGroup()->getPropertyBool(self::CONFIG_QUERY_TAG, true)){
			return $name . " [MV]";
		}
		return $name;
	}

	/**
	 * Sends the client version breakdown of the online players and the supported protocol range (used by /status).
	 */
	public static function sendStatus(CommandSender $sender, Server $server) : void{
		$clientVersions = [];
		foreach($server->getOnlinePlayers() as $player){
			$extraData = $player->getNetworkSession()->getPlayerInfo()?->getExtraData();
			$gameVersion = isset($extraData["GameVersion"]) && is_string($extraData["GameVersion"]) ? $extraData["GameVersion"] : "unknown";
			$clientVersions[$gameVersion] = ($clientVersions[$gameVersion] ?? 0) + 1;
		}
		if(count($clientVersions) > 0){
			ksort($clientVersions, SORT_NATURAL);
			$parts = [];
			foreach(Utils::stringifyKeys($clientVersions) as $clientVersion => $playerCount){
				$parts[] = TextFormat::AQUA . $clientVersion . TextFormat::RESET . " x" . $playerCount;
			}
			$sender->sendMessage(TextFormat::GOLD . "Client versions: " . TextFormat::RESET . implode(", ", $parts));
		}
		$sender->sendMessage(TextFormat::GOLD . "Supported protocols: " . TextFormat::RESET .
			min(ProtocolInfo::ACCEPTED_PROTOCOL) . " - " . ProtocolInfo::CURRENT_PROTOCOL .
			" (" . count(ProtocolInfo::ACCEPTED_PROTOCOL) . " versions)");
	}
}
