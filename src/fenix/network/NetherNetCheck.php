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

use pocketmine\network\mcpe\nethernet\NetherNetInterface;
use pocketmine\Server;
use function extension_loaded;

/**
 * PocketMine-Fenix: current Minecraft clients (verified with 26.65 on Windows) only join servers over NetherNet.
 * If NetherNet did not start - usually because PHP lacks the webrtc extension - the server still runs on RakNet,
 * but those clients fail to connect without any message on the server. This prints a clear error at startup.
 */
final class NetherNetCheck{
	private function __construct(){
		//NOOP
	}

	public static function warnIfUnavailable(Server $server) : void{
		foreach($server->getNetwork()->getInterfaces() as $interface){
			if($interface instanceof NetherNetInterface){
				return;
			}
		}

		$logger = $server->getLogger();
		$reason = extension_loaded("webrtc") ?
			"NetherNet is not enabled in transport.name (pocketmine.yml)" :
			"this PHP binary does not include the webrtc extension";
		$logger->error("NetherNet transport is not running: $reason.");
		$logger->error("Current Minecraft clients (for example 26.65 on Windows) connect only through NetherNet and will NOT be able to join; RakNet only serves older clients.");
		$logger->error("Use a PHP binary that ships ext-webrtc (https://github.com/axolotl-pm/PHP-Binaries/releases) and keep transport.name: nethernet,raknet.");
	}
}
