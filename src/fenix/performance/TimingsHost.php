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
use function in_array;
use function strtolower;
use function trim;

/**
 * `/timings paste` uploads to timings.host from pocketmine.yml. Servers that started on an older PocketMine-MP or on
 * the old Fenix `stable` still have `timings.pmmp.io` there: that host belonged to the archived PocketMine-MP project
 * and only answers with a redirect since 2026, so every upload fails. Such a host (or an empty one) is replaced by the
 * current default viewer, which is maintained by Axolotl-PM, and the owner is told once per paste.
 */
final class TimingsHost{
	/** Viewer used when the configured host is retired; the same default as resources/pocketmine.yml. */
	public const DEFAULT_HOST = "timings.axolotl-pm.org";
	/** Hosts known to be offline. */
	public const RETIRED_HOSTS = ["timings.pmmp.io"];

	private function __construct(){
		//NOOP
	}

	public static function isRetired(string $host) : bool{
		$host = strtolower(trim($host));
		return $host === "" || in_array($host, self::RETIRED_HOSTS, true);
	}

	/**
	 * Hook for TimingsCommand: the host to upload to.
	 */
	public static function resolve(string $host, ?CommandSender $sender = null) : string{
		if(!self::isRetired($host)){
			return $host;
		}
		if($sender !== null){
			$lang = Messages::langFromCode($sender->getLanguage()->getLang());
			$sender->sendMessage(TextFormat::YELLOW . Messages::get($lang, "timings.hostMoved", trim($host) === "" ? "(empty)" : trim($host), self::DEFAULT_HOST));
		}
		return self::DEFAULT_HOST;
	}
}
