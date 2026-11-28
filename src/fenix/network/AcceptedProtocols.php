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

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Utils;
use function array_unique;
use function array_values;
use function count;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function sort;

/**
 * PocketMine-Fenix: the `network.accepted-protocols` setting of pocketmine.yml, which restricts which of the
 * supported client protocols may join. Configured once at startup (FenixHooks::onConfigLoaded()); until then, and
 * whenever the setting is empty or unusable, every supported protocol is accepted.
 */
final class AcceptedProtocols{
	public const CONFIG_KEY = "network.accepted-protocols";

	/**
	 * @var int[]|null
	 * @phpstan-var list<int>|null
	 */
	private static ?array $accepted = null;

	private function __construct(){
		//NOOP
	}

	public static function configure(ServerConfigGroup $config, \Logger $logger) : void{
		self::$accepted = self::parse($config->getProperty(self::CONFIG_KEY, []), $logger);
	}

	/**
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function get() : array{
		return self::$accepted ?? ProtocolInfo::ACCEPTED_PROTOCOL;
	}

	public static function isRestricted() : bool{
		return self::get() !== ProtocolInfo::ACCEPTED_PROTOCOL;
	}

	public static function isAccepted(int $protocol) : bool{
		return in_array($protocol, self::get(), true);
	}

	/**
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function parse(mixed $configured, \Logger $logger) : array{
		if($configured === null || $configured === [] || $configured === ""){
			return ProtocolInfo::ACCEPTED_PROTOCOL;
		}
		if(!is_array($configured)){
			$logger->error(self::CONFIG_KEY . " must be a list of protocol numbers (for example [2193, 2225]), got " . get_debug_type($configured) . "; accepting every supported protocol");
			return ProtocolInfo::ACCEPTED_PROTOCOL;
		}

		$accepted = [];
		foreach(Utils::promoteKeys($configured) as $entry){
			$protocol = is_int($entry) ? $entry : (is_string($entry) && preg_match('/^[0-9]+$/', $entry) === 1 ? (int) $entry : null);
			if($protocol === null){
				$logger->warning("Ignoring invalid entry in " . self::CONFIG_KEY . ": " . (is_string($entry) ? "\"$entry\"" : get_debug_type($entry)));
			}elseif(!in_array($protocol, ProtocolInfo::ACCEPTED_PROTOCOL, true)){
				$logger->warning("Ignoring protocol $protocol in " . self::CONFIG_KEY . ": this version of PocketMine-Fenix does not support it");
			}else{
				$accepted[] = $protocol;
			}
		}

		if(count($accepted) === 0){
			$logger->error("None of the entries in " . self::CONFIG_KEY . " is a supported protocol; accepting every supported protocol instead. Supported: " . implode(", ", ProtocolInfo::ACCEPTED_PROTOCOL));
			return ProtocolInfo::ACCEPTED_PROTOCOL;
		}
		$accepted = array_values(array_unique($accepted));
		sort($accepted);
		return $accepted;
	}
}
