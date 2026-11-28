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

namespace pocketmine\fenix\performance;

use pocketmine\command\CommandSender;
use pocketmine\utils\TextFormat;
use pocketmine\YmlServerProperties;
use function in_array;
use function strtolower;
use function trim;

/**
 * Where `/timings paste` uploads to (timings.host in pocketmine.yml):
 *  - empty: uploads are disabled; `/timings paste` saves the report locally like `/timings report`;
 *  - `timings.pmmp.io` (still in old pocketmine.yml files): that host belonged to the archived PocketMine-MP project
 *    and only answers with a redirect since 2026, so the current default viewer (run by Axolotl-PM) is used instead;
 *  - anything else: used as written.
 */
final class TimingsHost{
	/** Viewer used instead of a retired host; the same default as resources/pocketmine.yml. */
	public const DEFAULT_HOST = "timings.axolotl-pm.org";
	/** Hosts known to be offline. */
	public const RETIRED_HOSTS = ["timings.pmmp.io"];

	private function __construct(){
		//NOOP
	}

	public static function isRetired(string $host) : bool{
		return in_array(strtolower(trim($host)), self::RETIRED_HOSTS, true);
	}

	public static function isDisabled(string $host) : bool{
		return trim($host) === "";
	}

	private static function configuredHost(CommandSender $sender) : string{
		return $sender->getServer()->getConfigGroup()->getPropertyString(YmlServerProperties::TIMINGS_HOST, self::DEFAULT_HOST);
	}

	/**
	 * Hook for TimingsCommand (mode): "paste" becomes "report" when uploads are disabled.
	 */
	public static function filterMode(string $mode, CommandSender $sender) : string{
		if($mode === "paste" && self::isDisabled(self::configuredHost($sender))){
			$sender->sendMessage(TextFormat::YELLOW . Messages::get(Messages::langFromCode($sender->getLanguage()->getLang()), "timings.uploadsDisabled"));
			return "report";
		}
		return $mode;
	}

	/**
	 * Hook for TimingsCommand (upload): the host to upload to.
	 */
	public static function resolve(string $host, ?CommandSender $sender = null) : string{
		if(!self::isRetired($host)){
			return $host;
		}
		if($sender !== null){
			$lang = Messages::langFromCode($sender->getLanguage()->getLang());
			$sender->sendMessage(TextFormat::YELLOW . Messages::get($lang, "timings.hostMoved", trim($host), self::DEFAULT_HOST));
		}
		return self::DEFAULT_HOST;
	}
}
