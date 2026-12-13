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

namespace pocketmine\fenix\privacy;

use pocketmine\fenix\lang\FenixLanguage;
use function date_default_timezone_set;
use function ini_set;
use function php_ini_loaded_file;

/**
 * Replaces the last step of upstream's Timezone::init(): when php.ini has no (valid) time zone and the system's could
 * not be read, upstream asks http://ip-api.com/json (plain HTTP, revealing the server's address) for one. Fenix never
 * does that lookup: it uses UTC and tells the operator, once the server's language is known, to set date.timezone.
 *
 * Hooked from Timezone::init() (one line before the lookup); the notice is logged by FenixHooks::onConfigLoaded().
 */
final class TimezoneFallback{
	private static bool $used = false;

	private function __construct(){
		//NOOP
	}

	/**
	 * Sets UTC and remembers that it was a fallback. Always returns true, so the hook can return right after it.
	 */
	public static function useUtc() : bool{
		ini_set("date.timezone", "UTC");
		date_default_timezone_set("UTC");
		self::$used = true;
		return true;
	}

	public static function wasUsed() : bool{
		return self::$used;
	}

	/**
	 * The one line to log at startup, or null when the time zone came from php.ini or the system.
	 */
	public static function getNotice(FenixLanguage $lang) : ?string{
		if(!self::$used){
			return null;
		}
		$ini = php_ini_loaded_file();
		return $lang->get("pocketmine.fenix.timezone.utcFallback", [
			"ini" => $ini !== false ? $ini : $lang->get("pocketmine.fenix.timezone.noIni"),
		]);
	}

	/**
	 * @internal for tests
	 */
	public static function reset() : void{
		self::$used = false;
	}
}
