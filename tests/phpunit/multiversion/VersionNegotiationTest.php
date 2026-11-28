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

namespace pocketmine\multiversion;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\handler\LoginPacketHandler;
use pocketmine\network\mcpe\handler\SessionStartPacketHandler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\types\login\clientdata\ClientData;
use pocketmine\network\PacketHandlingException;
use pocketmine\Server;
use pocketmine\ServerConfigGroup;
use pocketmine\thread\log\AttachableThreadSafeLogger;
use pocketmine\utils\Config;
use pocketmine\utils\Utils;
use Ramsey\Uuid\Uuid;
use function array_unique;
use function array_values;
use function count;
use function defined;
use function file_put_contents;
use function in_array;
use function intdiv;
use function is_int;
use function max;
use function min;
use function sort;
use function str_starts_with;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function yaml_emit;

/**
 * Accept / reject decision for client protocols and the 1.26.44 login sniffing, exercised without a socket.
 */
final class VersionNegotiationTest extends TestCase{

	public function testAcceptedProtocolListIsSane() : void{
		$accepted = ProtocolInfo::ACCEPTED_PROTOCOL;
		$sorted = $accepted;
		sort($sorted);
		self::assertSame($sorted, $accepted, "ACCEPTED_PROTOCOL must be sorted ascending (oldest first)");
		self::assertSame(array_values(array_unique($accepted)), $accepted, "ACCEPTED_PROTOCOL contains duplicates");
		self::assertSame(ProtocolInfo::CURRENT_PROTOCOL, max($accepted), "CURRENT_PROTOCOL must be the newest accepted protocol");
	}

	/**
	 * Adding a PROTOCOL_x_y_z constant but forgetting to accept it (or the reverse) is the classic way to
	 * silently drop a version.
	 */
	public function testEveryProtocolConstantIsAccepted() : void{
		$notAccepted = [];
		foreach(Utils::stringifyKeys((new \ReflectionClass(ProtocolInfo::class))->getConstants()) as $name => $value){
			if(str_starts_with($name, "PROTOCOL_") && is_int($value) && !in_array($value, ProtocolInfo::ACCEPTED_PROTOCOL, true)){
				$notAccepted[] = "$name = $value";
			}
		}
		self::assertSame([], $notAccepted, "ProtocolInfo declares protocol constants that are not in ACCEPTED_PROTOCOL");
	}

	/**
	 * @phpstan-return \Generator<string, array{int, bool}, void, void>
	 */
	public static function protocolDecisionProvider() : \Generator{
		$accepted = ProtocolInfo::ACCEPTED_PROTOCOL;
		foreach($accepted as $protocolId){
			yield "accept $protocolId" => [$protocolId, true];
		}
		$rejected = [0, min($accepted) - 1, max($accepted) + 1, max($accepted) + 1000];
		for($i = 1, $n = count($accepted); $i < $n; ++$i){
			//a protocol in the gap between two supported versions (e.g. an unsupported hotfix build)
			$middle = intdiv($accepted[$i - 1] + $accepted[$i], 2);
			if(!in_array($middle, $accepted, true)){
				$rejected[] = $middle;
			}
		}
		foreach(array_unique($rejected) as $protocolId){
			yield "reject $protocolId" => [$protocolId, false];
		}
	}

	/**
	 * @dataProvider protocolDecisionProvider
	 */
	public function testRequestNetworkSettingsDecision(int $protocolId, bool $expectAccepted) : void{
		$this->runRequestNetworkSettings($protocolId, ProtocolInfo::ACCEPTED_PROTOCOL, $expectAccepted);
	}

	public function testRequestNetworkSettingsHonoursConfiguredSubset() : void{
		$oldest = ProtocolInfo::ACCEPTED_PROTOCOL[0];
		$subset = [ProtocolInfo::CURRENT_PROTOCOL];
		$this->runRequestNetworkSettings(ProtocolInfo::CURRENT_PROTOCOL, $subset, true);
		$this->runRequestNetworkSettings($oldest, $subset, false);
	}

	/**
	 * @param int[] $acceptedByServer
	 * @phpstan-param list<int> $acceptedByServer
	 */
	private function runRequestNetworkSettings(int $protocolId, array $acceptedByServer, bool $expectAccepted) : void{
		$server = $this->createMock(Server::class);
		$server->method("getAcceptedProtocols")->willReturn($acceptedByServer);

		$session = $this->createMock(NetworkSession::class);
		$session->method("getServer")->willReturn($server);
		if($expectAccepted){
			$session->expects(self::once())->method("setProtocolId")->with($protocolId);
			$session->expects(self::once())->method("sendDataPacket");
			$session->expects(self::never())->method("disconnectIncompatibleProtocol");
		}else{
			$session->expects(self::never())->method("setProtocolId");
			$session->expects(self::once())->method("disconnectIncompatibleProtocol")->with($protocolId);
		}

		$succeeded = false;
		$handler = new SessionStartPacketHandler($session, function() use (&$succeeded) : void{
			$succeeded = true;
		});
		self::assertTrue($handler->handleRequestNetworkSettings(RequestNetworkSettingsPacket::create($protocolId)));
		self::assertSame($expectAccepted, $succeeded, "onSuccess callback " . ($expectAccepted ? "not " : "") . "called for protocol $protocolId");
	}

	/**
	 * @phpstan-return \Generator<string, array{mixed, list<int>}, void, void>
	 */
	public static function configuredProtocolsProvider() : \Generator{
		$all = ProtocolInfo::ACCEPTED_PROTOCOL;
		$oldest = $all[0];
		$newest = ProtocolInfo::CURRENT_PROTOCOL;
		yield "empty list means all" => [[], $all];
		yield "subset is sorted" => [[$newest, $oldest], [$oldest, $newest]];
		yield "numeric strings accepted" => [[(string) $newest], [$newest]];
		yield "unsupported entries ignored" => [[$newest, 12345], [$newest]];
		yield "non-numeric entries ignored" => [["latest", $oldest], [$oldest]];
		yield "only invalid entries falls back to all" => [[12345, "x"], $all];
	}

	/**
	 * @dataProvider configuredProtocolsProvider
	 * @phpstan-param list<int> $expected
	 */
	public function testConfiguredAcceptedProtocols(mixed $configured, array $expected) : void{
		$file = tempnam(sys_get_temp_dir(), "fenix-pm") . ".yml";
		file_put_contents($file, yaml_emit(["network" => ["accepted-protocols" => $configured]]));
		try{
			$serverReflect = new \ReflectionClass(Server::class);
			$server = $serverReflect->newInstanceWithoutConstructor();
			$serverReflect->getProperty("configGroup")->setValue($server, new ServerConfigGroup(new Config($file, Config::YAML), new Config($file . ".properties", Config::PROPERTIES)));
			$serverReflect->getProperty("logger")->setValue($server, self::nullLogger());

			self::assertSame($expected, $server->getAcceptedProtocols());
		}finally{
			@unlink($file);
			@unlink($file . ".properties");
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

	/**
	 * @phpstan-return \Generator<string, array{int, string, int|null}, void, void>
	 */
	public static function loginSniffingProvider() : \Generator{
		if(!defined(ProtocolInfo::class . "::PROTOCOL_1_26_44") || !defined(ProtocolInfo::class . "::PROTOCOL_1_26_40")){
			return;
		}
		yield "1.26.40 network protocol, 1.26.44 game version: upgraded" => [ProtocolInfo::PROTOCOL_1_26_40, "1.26.44", ProtocolInfo::PROTOCOL_1_26_44];
		yield "1.26.40 network protocol, 1.26.40 game version: unchanged" => [ProtocolInfo::PROTOCOL_1_26_40, "1.26.40", null];
		yield "1.26.40 network protocol, 1.26.43 game version: unchanged" => [ProtocolInfo::PROTOCOL_1_26_40, "1.26.43", null];
		yield "1.26.40 network protocol, 1.26.45 game version: unchanged" => [ProtocolInfo::PROTOCOL_1_26_40, "1.26.45", null];
		yield "other protocol, 1.26.44 game version: unchanged" => [ProtocolInfo::PROTOCOL_1_26_30, "1.26.44", null];
		yield "1.26.44 protocol stays as is" => [ProtocolInfo::PROTOCOL_1_26_44, "1.26.44", null];
	}

	/**
	 * LoginPacketHandler re-identifies 1.26.44 clients, which reuse the 1.26.40 network protocol number,
	 * from the GameVersion in their client data.
	 *
	 * @dataProvider loginSniffingProvider
	 */
	public function testLoginProtocolSniffing(int $sessionProtocol, string $gameVersion, ?int $expectedProtocol) : void{
		$session = $this->createMock(NetworkSession::class);
		$session->method("getProtocolId")->willReturn($sessionProtocol);
		if($expectedProtocol !== null){
			$session->expects(self::once())->method("setProtocolId")->with($expectedProtocol);
		}else{
			$session->expects(self::never())->method("setProtocolId");
		}

		$this->invokeLoginCommon($session, $gameVersion);
	}

	public function testLoginSniffingRejectsMalformedGameVersion() : void{
		if(!defined(ProtocolInfo::class . "::PROTOCOL_1_26_40")){
			self::markTestSkipped("no PROTOCOL_1_26_40 in this codebase");
		}
		$session = $this->createMock(NetworkSession::class);
		$session->method("getProtocolId")->willReturn(ProtocolInfo::PROTOCOL_1_26_40);
		$session->expects(self::never())->method("setProtocolId");

		$this->expectException(PacketHandlingException::class);
		$this->invokeLoginCommon($session, "not a version");
	}

	/**
	 * Runs LoginPacketHandler::processLoginCommon() up to (and including) the protocol sniffing step.
	 * Everything after it (skin parsing, player info, events) needs a running server and is cut short:
	 * the mocked session makes the skin step fail, which is irrelevant here.
	 */
	private function invokeLoginCommon(NetworkSession $session, string $gameVersion) : void{
		$clientData = new ClientData();
		$clientData->GameVersion = $gameVersion;

		$handler = new class($this->createMock(Server::class), $session, fn() => null, fn() => null, $clientData) extends LoginPacketHandler{
			public function __construct(Server $server, NetworkSession $session, \Closure $playerInfoConsumer, \Closure $authCallback, private ClientData $fakeClientData){
				parent::__construct($server, $session, $playerInfoConsumer, $authCallback);
			}

			protected function parseClientData(string $clientDataJwt) : ClientData{
				return $this->fakeClientData;
			}
		};

		$method = new \ReflectionMethod(LoginPacketHandler::class, "processLoginCommon");
		try{
			$packet = new LoginPacket();
			$packet->clientDataJwt = ""; //never parsed: parseClientData() is overridden
			$method->invoke($handler, $packet, "Steve", Uuid::uuid4(), "");
		}catch(PacketHandlingException $e){
			throw $e;
		}catch(\Throwable){
			//steps after sniffing need a real server/session; the assertions are on setProtocolId()
		}
	}
}
