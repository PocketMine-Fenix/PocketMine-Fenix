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

namespace pocketmine\fenix\updater;

use function constant;
use function defined;
use function is_string;

/**
 * PocketMine-Fenix: finds the PocketMine-Fenix.phar file the server was started from.
 *
 * The phar stub (build/server-phar-stub.php) runs the server from a decompressed copy in the system temp directory,
 * so Phar::running() points at that cache; replacing it has no effect because the next start rebuilds the cache from
 * the real phar. The stub records the real file in pocketmine\ORIGINAL_PHAR_PATH.
 */
final class RunningPhar{
	private const ORIGINAL_PHAR_PATH_CONSTANT = 'pocketmine\ORIGINAL_PHAR_PATH';

	private function __construct(){
		//NOOP
	}

	/**
	 * The installed phar to update, or null when the server runs from source.
	 */
	public static function installedPath() : ?string{
		$original = defined(self::ORIGINAL_PHAR_PATH_CONSTANT) ? constant(self::ORIGINAL_PHAR_PATH_CONSTANT) : null;
		return self::resolve(is_string($original) ? $original : null, \Phar::running(false));
	}

	/**
	 * @param string|null $originalPharPath value of pocketmine\ORIGINAL_PHAR_PATH, if defined
	 * @param string      $runningPhar      value of Phar::running(false)
	 */
	public static function resolve(?string $originalPharPath, string $runningPhar) : ?string{
		if($originalPharPath !== null && $originalPharPath !== ""){
			return $originalPharPath;
		}
		//started without the stub (e.g. php -dphar.readonly=0 with a phar:// path): the running phar is the real one
		return $runningPhar !== "" ? $runningPhar : null;
	}
}
