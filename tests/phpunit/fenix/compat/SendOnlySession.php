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

namespace pocketmine\fenix\compat;

use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use function is_array;
use function is_string;

/**
 * A NetworkSession that is only good for sendDataPacket(): the real code path of a packet (DataPacketSendEvent, then
 * encoding for the client's version), without a server or a connection.
 */
final class SendOnlySession{

	public static function create(int $protocolId) : NetworkSession{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		self::property("loggedIn")->setValue($session, true);
		self::property("protocolId")->setValue($session, $protocolId);
		return $session;
	}

	/**
	 * Returns the encoded packets sent since the last call.
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function takeSent(NetworkSession $session) : array{
		$property = self::property("sendBuffer");
		$buffer = $property->getValue($session);
		$property->setValue($session, []);
		$result = [];
		foreach(is_array($buffer) ? $buffer : [] as $packet){
			if(is_string($packet)){
				$result[] = $packet;
			}
		}
		return $result;
	}

	/**
	 * @phpstan-param \Closure(DataPacketSendEvent) : void $handler
	 */
	public static function listen(Plugin $plugin, \Closure $handler, int $priority = EventPriority::NORMAL) : void{
		HandlerListManager::global()->getListFor(DataPacketSendEvent::class)->register(
			new RegisteredListener($handler, $priority, $plugin, false, new TimingsHandler("test"))
		);
	}

	private static function property(string $name) : \ReflectionProperty{
		$property = new \ReflectionProperty(NetworkSession::class, $name);
		$property->setAccessible(true);
		return $property;
	}
}
