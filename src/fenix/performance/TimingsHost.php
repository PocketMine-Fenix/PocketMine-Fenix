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
 * What `/timings paste` does with timings.host (pocketmine.yml):
 *  - empty (`host: ""` or `host:` with nothing after it): uploads are disabled and the report is saved locally, like
 *    `/timings report`;
 *  - `timings.pmmp.io` (still in old pocketmine.yml files): that host belonged to the archived PocketMine-MP project and
 *    only answers with a redirect since 2026. Nothing is uploaded anywhere else without the owner choosing it: the
 *    report is saved locally and the owner is told how to set a working host;
 *  - anything else: uploaded as upstream does.
 */
final class TimingsHost{
	/** The default viewer in resources/pocketmine.yml, run by Axolotl-PM; suggested to owners of a retired host. */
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

	/**
	 * Hook for TimingsCommand: the /timings mode to run. "paste" becomes "report" when uploads are disabled or the
	 * configured host is retired.
	 */
	public static function filterMode(string $mode, CommandSender $sender) : string{
		if($mode !== "paste"){
			return $mode;
		}
		$host = $sender->getServer()->getConfigGroup()->getPropertyString(YmlServerProperties::TIMINGS_HOST, self::DEFAULT_HOST);
		$lang = Messages::langFromCode($sender->getLanguage()->getLang());
		if(self::isDisabled($host)){
			$sender->sendMessage(TextFormat::YELLOW . Messages::get($lang, "timings.uploadsDisabled"));
			return "report";
		}
		if(self::isRetired($host)){
			$sender->sendMessage(TextFormat::YELLOW . Messages::get($lang, "timings.hostRetired", trim($host), self::DEFAULT_HOST));
			return "report";
		}
		return $mode;
	}
}
