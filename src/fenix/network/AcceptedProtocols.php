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

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Utils;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function print_r;
use function sort;

/**
 * PocketMine-Fenix: resolves the `network.accepted-protocols` setting of pocketmine.yml, which lets server owners
 * restrict which of the supported client protocols may join.
 */
final class AcceptedProtocols{
	public const CONFIG_KEY = "network.accepted-protocols";

	private function __construct(){
		//NOOP
	}

	/**
	 * Returns the configured list of accepted protocols, or every supported protocol if the setting is empty.
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function fromConfig(ServerConfigGroup $config, \Logger $logger) : array{
		$configured = $config->getProperty(self::CONFIG_KEY, []);
		if($configured === null){
			$configured = [];
		}
		if(!is_array($configured)){
			throw new \InvalidArgumentException(self::CONFIG_KEY . " must be a list of protocol version numbers");
		}

		$accepted = [];
		foreach(Utils::promoteKeys($configured) as $protocol){
			if(!is_numeric($protocol)){
				$logger->warning("Ignoring non-numeric entry in " . self::CONFIG_KEY . ": " . print_r($protocol, true));
				continue;
			}
			$protocol = (int) $protocol;
			if(!in_array($protocol, ProtocolInfo::ACCEPTED_PROTOCOL, true)){
				$logger->warning("Ignoring unsupported protocol version $protocol in " . self::CONFIG_KEY . " (not in ProtocolInfo::ACCEPTED_PROTOCOL)");
				continue;
			}
			$accepted[] = $protocol;
		}

		if(count($accepted) === 0){
			return ProtocolInfo::ACCEPTED_PROTOCOL;
		}
		sort($accepted);
		$logger->info("Accepting client connections from the following protocols only: " . implode(", ", $accepted));
		return $accepted;
	}
}
