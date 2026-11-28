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

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function describeLines() : array{
		$lines = [
			FenixVersion::describe(),
			sprintf(
				"Multi-version support: accepting client protocols from %d up to %d (%d versions supported)",
				min(ProtocolInfo::ACCEPTED_PROTOCOL),
				ProtocolInfo::CURRENT_PROTOCOL,
				count(ProtocolInfo::ACCEPTED_PROTOCOL)
			),
		];
		if(AcceptedProtocols::isRestricted()){
			$lines[] = "Restricted by " . AcceptedProtocols::CONFIG_KEY . " to: " . implode(", ", AcceptedProtocols::get());
		}
		return $lines;
	}

	public static function describe() : string{
		return implode("\n", self::describeLines());
	}

	/**
	 * Appends a " [MV]" tag to the server's own MOTD in the server list, unless disabled in pocketmine.yml. Names set
	 * by plugins (anything other than the configured MOTD) are left alone.
	 */
	public static function applyServerListTag(Server $server, string $name) : string{
		if(
			$name === $server->getMotd() &&
			count(AcceptedProtocols::get()) > 1 &&
			$server->getConfigGroup()->getPropertyBool(self::CONFIG_QUERY_TAG, true)
		){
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
		if(AcceptedProtocols::isRestricted()){
			$sender->sendMessage(TextFormat::GOLD . "Accepted protocols: " . TextFormat::RESET . implode(", ", AcceptedProtocols::get()));
		}
	}
}
