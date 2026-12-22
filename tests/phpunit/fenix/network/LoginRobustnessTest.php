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
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\thread\ThreadSafeArray;
use pocketmine\entity\InvalidSkinException;
use pocketmine\entity\Skin;
use pocketmine\event\Event;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\SessionDisconnectEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\lang\Language;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\LegacySkinAdapter;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\EntityEventBroadcaster;
use pocketmine\network\mcpe\handler\HandshakePacketHandler;
use pocketmine\network\mcpe\handler\InGamePacketHandler;
use pocketmine\network\mcpe\handler\LoginPacketHandler;
use pocketmine\network\mcpe\handler\PacketHandler;
use pocketmine\network\mcpe\handler\PacketHandlerAction;
use pocketmine\network\mcpe\handler\ResourcePacksPacketHandler;
use pocketmine\network\mcpe\handler\SessionStartPacketHandler;
use pocketmine\network\mcpe\JwtException;
use pocketmine\network\mcpe\JwtUtils;
use pocketmine\network\mcpe\nethernet\NetherNetChannel;
use pocketmine\network\mcpe\nethernet\NetherNetInterface;
use pocketmine\network\mcpe\nethernet\NetherNetIpc;
use pocketmine\network\mcpe\nethernet\NetherNetPacketSender;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\PacketBroadcaster;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\types\skin\SkinData;
use pocketmine\network\mcpe\protocol\types\skin\SkinImage;
use pocketmine\network\mcpe\raklib\PthreadsChannelWriter;
use pocketmine\network\mcpe\raklib\RakLibInterface;
use pocketmine\network\mcpe\raklib\RakLibPacketSender;
use pocketmine\network\NetworkSessionManager;
use pocketmine\network\PacketHandlingException;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\thread\log\AttachableThreadSafeLogger;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\utils\Utils;
use raklib\server\ipc\UserToRakLibThreadMessageSender;
use function array_slice;
use function array_values;
use function base64_decode;
use function count;
use function spl_object_id;
use function str_contains;
use function str_repeat;

final class LoginRobustnessTest extends TestCase{
	private const INTERFACES = [NetherNetInterface::class, RakLibInterface::class];

	private RakLibInterface|NetherNetInterface $interface;
	/** @phpstan-var ThreadSafeArray<int, string> */
	private ThreadSafeArray $sentToThread;
	/** @var string[] */
	public static array $errors = [];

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

	public function testTooLargeGeometryFromAClientIsRejected() : void{
		$skin = static fn(int $size) => new SkinData("test", "", '{"geometry":{"default":"geometry.test"}}', new SkinImage(32, 64, str_repeat("\x00", 8192)), geometryDataJson: '"' . str_repeat("a", $size - 2) . '"');
		$adapter = new LegacySkinAdapter();
		$adapter->fromSkinData($skin(1024 * 1024));
		$this->expectException(InvalidSkinException::class);
		$this->expectExceptionMessage("Geometry data must be at most");
		$adapter->fromSkinData($skin(1024 * 1024 + 1));
	}

	public function testTooLargeBlockActorDataIsRejectedBeforeDecoding() : void{
		$session = $this->openSession(RakLibInterface::class);
		self::setProperty($session, "handlerActions", [BlockActorDataPacket::class => PacketHandlerAction::HANDLED]);
		$this->expectException(PacketHandlingException::class);
		$this->expectExceptionMessage("BlockActorDataPacket too large");
		$session->handleDataPacket(new BlockActorDataPacket(), str_repeat("\x00", 64 * 1024 + 1));
	}

	public function testInvalidArgumentWhileDecodingIsABadPacket() : void{
		$packet = new class extends DataPacket implements ServerboundPacket{
			public const NETWORK_ID = 1;

			protected function decodePayload(ByteBufferReader $in, int $protocolId) : void{
				throw new \InvalidArgumentException("invalid value");
			}

			protected function encodePayload(ByteBufferWriter $out, int $protocolId) : void{}

			public function handle(PacketHandlerInterface $handler) : bool{
				return true;
			}
		};
		$session = $this->openSession(RakLibInterface::class);
		self::setProperty($session, "handlerActions", [$packet::class => PacketHandlerAction::HANDLED]);
		$this->expectException(PacketHandlingException::class);
		$this->expectExceptionMessage("invalid value");
		$session->handleDataPacket($packet, "\x01");
	}

	private static function setProperty(object $object, string $name, mixed $value) : void{
		(new \ReflectionProperty($object, $name))->setValue($object, $value);
	}

	/**
	 * Creates the interface without its thread, and a real session connected through it.
	 *
	 * @phpstan-param class-string<RakLibInterface|NetherNetInterface> $interfaceClass
	 */
	private function openSession(string $interfaceClass) : NetworkSession{
		$logger = new class extends AttachableThreadSafeLogger{
			public function emergency($message){}
			public function alert($message){}
			public function critical($message){}
			public function error($message){}
			public function warning($message){}
			public function notice($message){}
			public function info($message){}
			public function debug($message){}
			public function log($level, $message){
				if($level === \LogLevel::ERROR){
					LoginRobustnessTest::$errors[] = $message;
				}
			}
			public function logException(\Throwable $e, $trace = null){}
		};
		self::$errors = [];

		$server = self::createStub(Server::class);
		$server->method("getLogger")->willReturn($logger);
		$server->method("getLanguage")->willReturn(new Language("eng"));

		$this->interface = (new \ReflectionClass($interfaceClass))->newInstanceWithoutConstructor();
		$this->sentToThread = new ThreadSafeArray();
		self::setProperty($this->interface, "server", $server);
		if($this->interface instanceof RakLibInterface){
			self::setProperty($this->interface, "interface", new UserToRakLibThreadMessageSender(new PthreadsChannelWriter($this->sentToThread)));
			$sender = new RakLibPacketSender(1, $this->interface);
		}else{
			self::setProperty($this->interface, "toThread", new NetherNetChannel($this->sentToThread));
			$sender = new NetherNetPacketSender(1, $this->interface);
		}

		$session = new NetworkSession(
			$server,
			new NetworkSessionManager(),
			PacketPool::getInstance(),
			$sender,
			self::createStub(PacketBroadcaster::class),
			self::createStub(EntityEventBroadcaster::class),
			ZlibCompressor::getInstance(),
			self::createStub(TypeConverter::class),
			"192.0.2.1",
			12345
		);
		self::setProperty($this->interface, "sessions", [1 => $session]);
		if($this->interface instanceof NetherNetInterface){
			self::setProperty($this->interface, "sessionIds", [spl_object_id($session) => 1]);
		}
		return $session;
	}

	private function deliverNetworkSettingsRequest(int $protocolVersion = ProtocolInfo::CURRENT_PROTOCOL) : void{
		$out = new ByteBufferWriter();
		PacketBatch::encodePackets($out, ProtocolInfo::CURRENT_PROTOCOL, [RequestNetworkSettingsPacket::create($protocolVersion)]);
		if($this->interface instanceof RakLibInterface){
			$this->interface->onPacketReceive(1, "\xfe" . $out->getData());
		}else{
			(new \ReflectionMethod($this->interface, "handlePacket"))->invoke($this->interface, 1, $out->getData());
		}
	}

	/**
	 * @phpstan-param class-string<Event> $event
	 */
	private function addBrokenListener(string $event) : void{
		HandlerListManager::global()->getListFor($event)->register(new RegisteredListener(
			static function(Event $event) : void{ throw new \LogicException("test error"); },
			EventPriority::NORMAL,
			self::createStub(Plugin::class),
			true,
			new TimingsHandler("test")
		));
	}

	protected function setUp() : void{
		Timings::init();
	}

	protected function tearDown() : void{
		HandlerListManager::global()->unregisterAll();
	}

	private function assertClosed(NetworkSession $session) : void{
		self::assertFalse((new \ReflectionProperty($session, "connected"))->getValue($session));
		self::assertNull($session->getHandler());
		self::assertSame([], (new \ReflectionProperty($this->interface, "sessions"))->getValue($this->interface));

		/** @phpstan-var ThreadSafeArray<int, string> $expected */
		$expected = new ThreadSafeArray();
		if($this->interface instanceof RakLibInterface){
			$sender = new UserToRakLibThreadMessageSender(new PthreadsChannelWriter($expected));
			$sender->closeSession(1);
			$sender->blockAddress("192.0.2.1", 5);
		}else{
			(new NetherNetChannel($expected))->write(NetherNetIpc::closeSession(1));
		}
		self::assertSame((array) $expected, array_slice(array_values((array) $this->sentToThread), -count($expected)));
	}

	/**
	 * @return \Generator<string, array{class-string<RakLibInterface|NetherNetInterface>, class-string<PacketHandler>|null, bool, bool}>
	 */
	public static function sessionStates() : \Generator{
		foreach(self::INTERFACES as $interface){
			yield "$interface session start" => [$interface, SessionStartPacketHandler::class, false, true];
			yield "$interface login" => [$interface, LoginPacketHandler::class, false, true];
			yield "$interface login verification" => [$interface, null, false, true];
			yield "$interface handshake" => [$interface, HandshakePacketHandler::class, false, true];
			yield "$interface resource packs" => [$interface, ResourcePacksPacketHandler::class, true, false];
			yield "$interface player creation" => [$interface, null, true, false];
			yield "$interface in game" => [$interface, InGamePacketHandler::class, true, false];
		}
	}

	/**
	 * @phpstan-param class-string<RakLibInterface|NetherNetInterface> $interfaceClass
	 * @phpstan-param class-string<PacketHandler>|null $handlerClass
	 */
	#[DataProvider("sessionStates")]
	public function testUnexpectedErrorClosesOnlyAConnectionThatIsStillLoggingIn(string $interfaceClass, ?string $handlerClass, bool $loggedIn, bool $contained) : void{
		$session = $this->openSession($interfaceClass);
		self::setProperty($session, "handler", $handlerClass === null ? null : (new \ReflectionClass($handlerClass))->newInstanceWithoutConstructor());
		self::setProperty($session, "loggedIn", $loggedIn);
		$this->addBrokenListener(DataPacketDecodeEvent::class);
		if(!$contained){
			$this->expectException(\LogicException::class);
			$this->expectExceptionMessage("test error");
		}
		$this->deliverNetworkSettingsRequest();
		$this->assertClosed($session);
		self::assertCount(1, self::$errors);
	}

	/**
	 * @return \Generator<string, array{class-string<RakLibInterface|NetherNetInterface>}>
	 */
	public static function interfaces() : \Generator{
		foreach(self::INTERFACES as $interface){
			yield $interface => [$interface];
		}
	}

	/**
	 * @phpstan-param class-string<RakLibInterface|NetherNetInterface> $interfaceClass
	 */
	#[DataProvider("interfaces")]
	public function testErrorWhileDisconnectingStillClosesTheConnection(string $interfaceClass) : void{
		$session = $this->openSession($interfaceClass);
		$this->addBrokenListener(SessionDisconnectEvent::class);
		$this->deliverNetworkSettingsRequest(protocolVersion: 1);
		$this->assertClosed($session);
		self::assertCount(1, self::$errors);
	}

	/**
	 * @phpstan-param class-string<RakLibInterface|NetherNetInterface> $interfaceClass
	 */
	#[DataProvider("interfaces")]
	public function testErrorThatRepeatsWhileClosingIsContained(string $interfaceClass) : void{
		$session = $this->openSession($interfaceClass);
		$this->addBrokenListener(DataPacketSendEvent::class);
		$this->deliverNetworkSettingsRequest();
		$this->assertClosed($session);
		self::assertCount(2, self::$errors);
	}

	public function testStackTraceIsPrintedOncePerPlace() : void{
		$error = new \LogicException("unique error");
		foreach([true, false] as $withTrace){
			self::assertTrue(LoginErrorBarrier::closeSession($this->openSession(RakLibInterface::class), $error));
			self::assertSame($withTrace, str_contains(self::$errors[0], "unique error"));
		}
		self::assertStringContainsString("LoginRobustnessTest(" . $error->getLine() . ")", self::$errors[0]);
	}
}
