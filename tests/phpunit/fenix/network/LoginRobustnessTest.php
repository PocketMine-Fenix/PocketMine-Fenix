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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\InvalidSkinException;
use pocketmine\entity\Skin;
use pocketmine\network\mcpe\handler\HandshakePacketHandler;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\LoginPacketHandler;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\handler\ResourcePacksPacketHandler;
use pocketmine\network\mcpe\handler\SessionStartPacketHandler;
use pocketmine\network\mcpe\JwtException;
use pocketmine\network\mcpe\JwtUtils;
use pocketmine\network\mcpe\nethernet\NetherNetInterface;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\raklib\RakLibInterface;
use pocketmine\Server;
use pocketmine\thread\log\AttachableThreadSafeLogger;
use pocketmine\utils\Utils;
use function base64_decode;
use function str_contains;
use function str_repeat;

final class LoginRobustnessTest extends TestCase{
	private CapturingLogger $sessionLogger;

	private static function skin(string $geometry) : Skin{
		return new Skin("test", str_repeat("\x00", 8192), "", "geometry.test", $geometry);
	}

	/**
	 * @return \Generator<string, array{string}>
	 */
	public static function unusableGeometry() : \Generator{
		yield "number too large to encode again" => ['{"a":1e999}'];
		yield "same with a comment, which uses the other decoder" => ["{\"a\":1e999 /* x */}"];
		yield "not JSON" => ["{"];
	}

	#[DataProvider("unusableGeometry")]
	public function testUnusableGeometryIsRejectedAsAnInvalidSkin(string $geometry) : void{
		$this->expectException(InvalidSkinException::class);
		self::skin($geometry);
	}

	public function testGeometryIsStillCompacted() : void{
		self::assertSame('{"a":[1,2.5,"b"]}', self::skin("{\n  \"a\": [1, 2.5, \"b\"]\n}")->getGeometryData());
		self::assertSame('{"a":1}', self::skin("{\n  \"a\": 1 // comment\n}")->getGeometryData());
	}

	public function testKeyOnAnotherCurveIsRejected() : void{
		//public key only; the signature is never looked at, because the key is refused first
		$key = Utils::assumeNotFalse(base64_decode("MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEQZ3e8OKJGSwlVf8d3HEW3dautI4DWdLOE/P8VK0zhvhZkgzjMuhZf1ypPnNP3YbGndmwSFBsoDd8qCceBah4Cg==", true));
		$jwt = "e30.e30." . JwtUtils::b64UrlEncode(str_repeat("\x01", 96));
		$this->expectException(JwtException::class);
		$this->expectExceptionMessage("secp384r1");
		JwtUtils::verify($jwt, $key, true);
	}

	/**
	 * @phpstan-param class-string<PacketHandler> $handlerClass
	 */
	private function brokenSession(string $handlerClass, bool $expectClosed) : NetworkSession{
		$session = $this->createMock(NetworkSession::class);
		$session->method("getHandler")->willReturn((new \ReflectionClass($handlerClass))->newInstanceWithoutConstructor());
		$session->method("getLogger")->willReturn($this->sessionLogger = new CapturingLogger());
		$session->method("handleEncoded")->willThrowException(new \LogicException("test error"));
		$session->expects($expectClosed ? self::once() : self::never())->method("disconnectWithError");
		return $session;
	}

	/**
	 * @phpstan-param class-string $interfaceClass
	 */
	private function deliverPacket(string $interfaceClass, NetworkSession $session) : void{
		$server = $this->createMock(Server::class);
		$server->method("getLogger")->willReturn(self::nullLogger());

		$reflect = new \ReflectionClass($interfaceClass);
		$interface = $reflect->newInstanceWithoutConstructor();
		$reflect->getProperty("sessions")->setValue($interface, [1 => $session]);
		$reflect->getProperty("server")->setValue($interface, $server);
		if($interface instanceof RakLibInterface){
			$interface->onPacketReceive(1, "\xfepayload");
		}else{
			$reflect->getMethod("handlePacket")->invoke($interface, 1, "payload");
		}
	}

	/**
	 * @return \Generator<string, array{class-string, class-string<PacketHandler>, bool}>
	 */
	public static function sessionStates() : \Generator{
		foreach([NetherNetInterface::class, RakLibInterface::class] as $interface){
			foreach([
				SessionStartPacketHandler::class => true,
				LoginPacketHandler::class => true,
				HandshakePacketHandler::class => true,
				ResourcePacksPacketHandler::class => false,
				InGamePacketHandler::class => false,
			] as $handler => $contained){
				yield "$interface $handler" => [$interface, $handler, $contained];
			}
		}
	}

	/**
	 * @phpstan-param class-string $interfaceClass
	 * @phpstan-param class-string<PacketHandler> $handlerClass
	 */
	#[DataProvider("sessionStates")]
	public function testUnexpectedErrorClosesOnlyAConnectionThatIsStillLoggingIn(string $interfaceClass, string $handlerClass, bool $contained) : void{
		$session = $this->brokenSession($handlerClass, $contained);
		if(!$contained){
			$this->expectException(\LogicException::class);
			$this->expectExceptionMessage("test error");
		}
		$this->deliverPacket($interfaceClass, $session);
		self::assertCount(1, $this->sessionLogger->other);
	}

	public function testStackTraceIsPrintedOncePerPlace() : void{
		$error = new \LogicException("unique error");
		foreach([true, false] as $withTrace){
			self::assertTrue(LoginErrorBarrier::closeSession($this->brokenSession(LoginPacketHandler::class, true), $error));
			self::assertSame($withTrace, str_contains($this->sessionLogger->other[0], "unique error"));
		}
	}

	private static function nullLogger() : AttachableThreadSafeLogger{
		return new class extends AttachableThreadSafeLogger{
			public function emergency($message){}
			public function alert($message){}
			public function critical($message){}
			public function error($message){}
			public function warning($message){}
			public function notice($message){}
			public function info($message){}
			public function debug($message){}
			public function log($level, $message){}
			public function logException(\Throwable $e, $trace = null){}
		};
	}
}
