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

namespace pocketmine\fenix\multiversion;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\fenix\network\AcceptedProtocols;
use pocketmine\network\mcpe\compression\Compressor;
use pocketmine\network\mcpe\handler\LoginPacketHandler;
use pocketmine\network\mcpe\handler\SessionStartPacketHandler;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\network\mcpe\protocol\types\login\AuthenticationInfo;
use pocketmine\network\mcpe\protocol\types\login\AuthenticationType;
use pocketmine\network\mcpe\protocol\types\login\clientdata\ClientData;
use pocketmine\network\PacketHandlingException;
use pocketmine\Server;
use pocketmine\ServerConfigGroup;
use pocketmine\thread\log\AttachableThreadSafeLogger;
use pocketmine\utils\Config;
use function array_unique;
use function array_values;
use function count;
use function defined;
use function file_put_contents;
use function in_array;
use function intdiv;
use function max;
use function min;
use function sort;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function yaml_emit;

/**
 * Accept / reject decision for client protocols and the 26.40 / 26.44 login sniffing, exercised without a socket.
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
	 * A PROTOCOL_x_y_z constant that is not accepted on the wire must be an internal protocol the server switches
	 * sessions to after login (upstream's 2167 for 26.40-26.43). Such protocols must lie inside the accepted range;
	 * anything else is a version that was declared and then forgotten.
	 */
	public function testNonAcceptedProtocolConstantsAreInternalProtocols() : void{
		$min = min(ProtocolInfo::ACCEPTED_PROTOCOL);
		$outside = [];
		foreach(KnownProtocols::internal() as $protocolId){
			if($protocolId < $min || $protocolId > ProtocolInfo::CURRENT_PROTOCOL){
				$outside[] = $protocolId;
			}
		}
		self::assertSame([], $outside, "ProtocolInfo declares protocol constants outside the accepted range that are not accepted");
	}

	/**
	 * Internal protocols are never accepted directly from RequestNetworkSettings.
	 */
	public function testInternalProtocolsAreRejectedOnTheWire() : void{
		$internal = KnownProtocols::internal();
		if(count($internal) === 0){
			self::markTestSkipped("this protocol library declares no internal protocols");
		}
		foreach($internal as $protocolId){
			$this->runRequestNetworkSettings($protocolId, ProtocolInfo::ACCEPTED_PROTOCOL, false);
		}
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
		//network.accepted-protocols lives in AcceptedProtocols (configured from pocketmine.yml at startup)
		self::setAcceptedProtocols($acceptedByServer);

		$compressor = $this->createMock(Compressor::class);
		$compressor->method("getNetworkType")->willReturn(CompressionAlgorithm::cases()[0]);

		$session = $this->createMock(NetworkSession::class);
		$session->method("getCompressor")->willReturn($compressor);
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
			AcceptedProtocols::configure(new ServerConfigGroup(new Config($file, Config::YAML), new Config($file . ".properties", Config::PROPERTIES)), self::nullLogger());
			self::assertSame($expected, AcceptedProtocols::get());
		}finally{
			@unlink($file);
			@unlink($file . ".properties");
		}
	}

	public function testScalarAcceptedProtocolsFallsBackToAll() : void{
		self::assertSame(ProtocolInfo::ACCEPTED_PROTOCOL, AcceptedProtocols::parse(ProtocolInfo::CURRENT_PROTOCOL, self::nullLogger()));
		self::assertSame(ProtocolInfo::ACCEPTED_PROTOCOL, AcceptedProtocols::parse("2225", self::nullLogger()));
	}

	/**
	 * @param int[]|null $protocols
	 * @phpstan-param list<int>|null $protocols
	 */
	private static function setAcceptedProtocols(?array $protocols) : void{
		(new \ReflectionProperty(AcceptedProtocols::class, "accepted"))->setValue(null, $protocols);
	}

	protected function tearDown() : void{
		self::setAcceptedProtocols(null);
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
		$wire = ProtocolInfo::PROTOCOL_1_26_44;
		$internal = ProtocolInfo::PROTOCOL_1_26_40;
		yield "wire $wire, game 1.26.40: switched to $internal" => [$wire, "1.26.40", $internal];
		yield "wire $wire, game 1.26.43: switched to $internal" => [$wire, "1.26.43", $internal];
		yield "wire $wire, game 1.26.44: unchanged" => [$wire, "1.26.44", null];
		yield "wire $wire, game 1.26.45: unchanged" => [$wire, "1.26.45", null];
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $other){
			if($other !== $wire){
				yield "wire $other, game 1.26.40: unchanged" => [$other, "1.26.40", null];
			}
		}
	}

	/**
	 * 26.40-26.43 and 26.44 clients both announce the same network protocol although 26.44 changed the wire
	 * format; LoginPacketHandler tells them apart from the GameVersion in the client data.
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

		$this->runLogin($session, $gameVersion);
	}

	public function testLoginSniffingRejectsMalformedGameVersion() : void{
		if(!defined(ProtocolInfo::class . "::PROTOCOL_1_26_44")){
			self::markTestSkipped("no PROTOCOL_1_26_44 in this codebase");
		}
		$session = $this->createMock(NetworkSession::class);
		$session->method("getProtocolId")->willReturn(ProtocolInfo::PROTOCOL_1_26_44);
		$session->expects(self::never())->method("setProtocolId");

		$error = $this->runLogin($session, "not a version");
		self::assertInstanceOf(PacketHandlingException::class, $error);
		self::assertInstanceOf(\InvalidArgumentException::class, $error->getPrevious(), "expected the GameVersion parse error, got: " . $error->getMessage());
	}

	/**
	 * Runs LoginPacketHandler::handleLogin() through the protocol sniffing step. Authentication data and client
	 * data are stubbed; the authentication step after the sniffing fails on the empty token, which is irrelevant
	 * here (the assertions are on setProtocolId()).
	 *
	 * @return \Throwable|null the error that ended the login, if any
	 */
	private function runLogin(NetworkSession $session, string $gameVersion) : ?\Throwable{
		$clientData = new ClientData();
		$clientData->GameVersion = $gameVersion;
		$authInfo = new AuthenticationInfo();
		$authInfo->AuthenticationType = AuthenticationType::FULL->value;
		$authInfo->Token = "";
		$authInfo->Certificate = "";

		$handler = new class($this->createMock(Server::class), $session, fn() => null, fn() => null, $clientData, $authInfo) extends LoginPacketHandler{
			public function __construct(Server $server, NetworkSession $session, \Closure $playerInfoConsumer, \Closure $authCallback, private ClientData $fakeClientData, private AuthenticationInfo $fakeAuthInfo){
				parent::__construct($server, $session, $playerInfoConsumer, $authCallback);
			}

			protected function parseAuthInfo(string $authInfo) : AuthenticationInfo{
				return clone $this->fakeAuthInfo;
			}

			protected function parseClientData(string $clientDataJwt) : ClientData{
				return $this->fakeClientData;
			}
		};

		$packet = new LoginPacket();
		$packet->authInfoJson = "";
		$packet->clientDataJwt = "";
		try{
			$handler->handleLogin($packet);
		}catch(\Throwable $e){
			return $e;
		}
		return null;
	}
}
