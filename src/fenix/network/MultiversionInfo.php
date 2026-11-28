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
use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\Server;
use pocketmine\utils\TextFormat;
use pocketmine\utils\Utils;
use function count;
use function implode;
use function is_string;
use function ksort;
use function max;
use function mb_substr;
use function min;
use function preg_replace;
use function sprintf;
use const SORT_NATURAL;

/**
 * PocketMine-Fenix: human-readable information about the multi-version support of the server
 * (startup log, --version, /version, /status and the server list tag).
 */
final class MultiversionInfo{
	public const CONFIG_QUERY_TAG = "network.query-multiversion-tag";
	private const MAX_GAME_VERSION_LENGTH = 32;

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
				"Multi-version support: Minecraft %s (%d versions, protocols %d to %d)",
				SupportedVersions::describeRange(ProtocolInfo::ACCEPTED_PROTOCOL),
				count(ProtocolInfo::ACCEPTED_PROTOCOL),
				min(ProtocolInfo::ACCEPTED_PROTOCOL),
				max(ProtocolInfo::ACCEPTED_PROTOCOL)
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
	 * Translated version of describe() for /version: the Fenix release line, then the accepted Minecraft versions
	 * (honouring network.accepted-protocols) in the sender's language.
	 */
	public static function describeFor(CommandSender $sender) : string{
		$accepted = AcceptedProtocols::get();
		if(count($accepted) === 0){
			return self::describe();
		}
		return FenixVersion::describe() . "\n" . (new FenixLanguage($sender->getLanguage()->getLang()))->get("pocketmine.fenix.command.version.minecraftVersions", [
			"versions" => TextFormat::GREEN . SupportedVersions::describeRange($accepted) . TextFormat::RESET,
			"count" => count($accepted),
			"minProtocol" => min($accepted),
			"maxProtocol" => max($accepted),
		]);
	}

	/**
	 * The game version a client reported at login, made safe to print: the value comes from the client, so colour
	 * codes and control characters are removed and the length is capped.
	 *
	 * @param mixed[]|null $extraData PlayerInfo::getExtraData()
	 */
	public static function clientGameVersion(?array $extraData) : string{
		$raw = $extraData["GameVersion"] ?? null;
		if(!is_string($raw)){
			return "unknown";
		}
		$clean = (string) preg_replace('/[\x00-\x1f\x7f]/', "", TextFormat::clean($raw));
		$clean = mb_substr($clean, 0, self::MAX_GAME_VERSION_LENGTH);
		return $clean !== "" ? $clean : "unknown";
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
	 * Sends the players online, their client versions and the accepted Minecraft versions (used by /status).
	 */
	public static function sendStatus(CommandSender $sender, Server $server) : void{
		$lang = new FenixLanguage($sender->getLanguage()->getLang());

		$onlinePlayers = $server->getOnlinePlayers();
		$sender->sendMessage(TextFormat::GOLD . $lang->get("pocketmine.fenix.command.status.players", [
			"online" => TextFormat::RED . count($onlinePlayers) . TextFormat::GOLD,
			"max" => TextFormat::RED . $server->getMaxPlayers() . TextFormat::GOLD
		]));

		$clientVersions = [];
		foreach($onlinePlayers as $player){
			$extraData = $player->getNetworkSession()->getPlayerInfo()?->getExtraData();
			$gameVersion = self::clientGameVersion($extraData);
			$clientVersions[$gameVersion] = ($clientVersions[$gameVersion] ?? 0) + 1;
		}
		if(count($clientVersions) > 0){
			ksort($clientVersions, SORT_NATURAL);
			$parts = [];
			foreach(Utils::stringifyKeys($clientVersions) as $clientVersion => $playerCount){
				$parts[] = TextFormat::AQUA . $clientVersion . TextFormat::RESET . " x" . $playerCount;
			}
			$sender->sendMessage(TextFormat::GOLD . $lang->get("pocketmine.fenix.command.status.clientVersions", ["versions" => TextFormat::RESET . implode(", ", $parts)]));
		}

		$accepted = AcceptedProtocols::get();
		$sender->sendMessage(TextFormat::GOLD . $lang->get("pocketmine.fenix.command.status.minecraftVersions", [
			"versions" => TextFormat::AQUA . SupportedVersions::describeRange($accepted) . TextFormat::GOLD,
			"count" => count($accepted)
		]));
	}
}
