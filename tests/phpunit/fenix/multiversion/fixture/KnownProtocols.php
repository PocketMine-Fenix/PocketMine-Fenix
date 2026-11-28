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

namespace pocketmine\fenix\multiversion\fixture;

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Utils;
use function array_diff;
use function array_unique;
use function array_values;
use function in_array;
use function is_int;
use function sort;
use function str_starts_with;

/**
 * The protocols a session can be in, derived from ProtocolInfo only (never a hard-coded list):
 *  - accepted protocols: what clients may announce in RequestNetworkSettings (ACCEPTED_PROTOCOL);
 *  - internal protocols: PROTOCOL_* constants that are not accepted on the wire but that the server switches a
 *    session to after login (e.g. upstream's 2167 for 26.40-26.43 clients, which announce 2168).
 * Both kinds need full encode/decode and translation support.
 */
final class KnownProtocols{

	/**
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function all() : array{
		$protocols = ProtocolInfo::ACCEPTED_PROTOCOL;
		foreach(Utils::stringifyKeys((new \ReflectionClass(ProtocolInfo::class))->getConstants()) as $name => $value){
			if(str_starts_with($name, "PROTOCOL_") && is_int($value)){
				$protocols[] = $value;
			}
		}
		$protocols = array_values(array_unique($protocols));
		sort($protocols);
		return $protocols;
	}

	/**
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function internal() : array{
		return array_values(array_diff(self::all(), ProtocolInfo::ACCEPTED_PROTOCOL));
	}

	public static function isInternal(int $protocolId) : bool{
		return !in_array($protocolId, ProtocolInfo::ACCEPTED_PROTOCOL, true);
	}
}
