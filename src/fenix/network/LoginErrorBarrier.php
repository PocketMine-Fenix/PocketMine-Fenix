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

use pocketmine\lang\KnownTranslationFactory;
use pocketmine\network\mcpe\handler\HandshakePacketHandler;
use pocketmine\network\mcpe\handler\LoginPacketHandler;
use pocketmine\network\mcpe\handler\SessionStartPacketHandler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\utils\Utils;
use function count;
use function implode;

/**
 * Upstream stops the server on any unexpected error while handling a packet, because the world or an inventory may be
 * half changed by then. A session that is still logging in has touched neither, so closing it is enough.
 */
final class LoginErrorBarrier{
	/** Distinct errors printed with their stack trace; repeats and anything beyond this get one line. */
	private const MAX_FULL_REPORTS = 16;

	/** @phpstan-var array<string, true> */
	private static array $reported = [];

	private function __construct(){
		//NOOP
	}

	/**
	 * @return bool whether the session was closed; if false, the caller must rethrow the error
	 */
	public static function closeSession(NetworkSession $session, \Throwable $e) : bool{
		$handler = $session->getHandler();
		if(
			!$handler instanceof SessionStartPacketHandler &&
			!$handler instanceof LoginPacketHandler &&
			!$handler instanceof HandshakePacketHandler
		){
			return false;
		}

		$place = $e::class . "@" . $e->getFile() . ":" . $e->getLine();
		$details = ": " . $e::class;
		if(!isset(self::$reported[$place]) && count(self::$reported) < self::MAX_FULL_REPORTS){
			self::$reported[$place] = true;
			$details = "\n" . implode("\n", Utils::printableExceptionInfo($e));
		}
		$session->getLogger()->error("Closed a connection because of an unexpected error during login" . $details);

		$session->disconnectWithError(
			reason: "Unexpected error during login",
			disconnectScreenMessage: KnownTranslationFactory::pocketmine_disconnect_error_internal()
		);
		return true;
	}
}
