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

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Utils;
use function count;
use function is_int;
use function max;
use function min;
use function preg_match;
use function version_compare;

/**
 * Turns client protocol numbers into the Minecraft version names that server owners actually recognise.
 *
 * Names are derived from the ProtocolInfo::PROTOCOL_X_Y_Z constants, so newly added protocols are picked up
 * automatically.
 *
 * @internal
 */
final class SupportedVersions{

	/**
	 * @var string[]|null
	 * @phpstan-var array<int, string>|null
	 */
	private static ?array $names = null;

	private function __construct(){
		//NOOP
	}

	/**
	 * @return string[] protocol => version name
	 * @phpstan-return array<int, string>
	 */
	private static function getNames() : array{
		if(self::$names === null){
			$names = [];
			foreach(Utils::stringifyKeys((new \ReflectionClass(ProtocolInfo::class))->getConstants()) as $constName => $value){
				if(!is_int($value) || preg_match('/^PROTOCOL_(\d+)_(\d+)_(\d+)$/', $constName, $matches) !== 1){
					continue;
				}
				$version = $matches[1] . "." . $matches[2] . "." . $matches[3];
				//when several game versions share a protocol, the oldest one is the most useful lower bound
				if(!isset($names[$value]) || version_compare($version, $names[$value], "<")){
					$names[$value] = $version;
				}
			}
			$names[ProtocolInfo::CURRENT_PROTOCOL] = ProtocolInfo::MINECRAFT_VERSION_NETWORK;
			self::$names = $names;
		}
		return self::$names;
	}

	/**
	 * Returns the game version name for the given protocol, e.g. "1.21.50".
	 */
	public static function getVersionName(int $protocol) : string{
		return self::getNames()[$protocol] ?? "protocol $protocol";
	}

	/**
	 * Returns a human-readable range for the given protocols, e.g. "1.20.0 - 1.26.44".
	 *
	 * @param int[] $protocols
	 * @phpstan-param list<int> $protocols
	 */
	public static function describeRange(array $protocols) : string{
		if(count($protocols) === 0){
			return "-";
		}
		$min = self::getVersionName(min($protocols));
		$max = self::getVersionName(max($protocols));
		return $min === $max ? $min : "$min - $max";
	}

	/**
	 * Returns every protocol this build of the server can speak, regardless of configuration.
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function getAllSupported() : array{
		return ProtocolInfo::ACCEPTED_PROTOCOL;
	}
}
