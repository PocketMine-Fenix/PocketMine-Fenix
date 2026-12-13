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

namespace pocketmine\fenix\multiversion\smoke;

use PHPUnit\Framework\TestCase;
use function explode;

/**
 * The log parser of nethernet-real-client-trials.php. The fixture lines have the format of the real messages (see
 * NetherNetTrialObservation's class comment and UPSTREAM.md, "NetherNet, RakNet and PHP binaries").
 */
final class NetherNetTrialObservationTest extends TestCase{

	/**
	 * @return list<string>
	 */
	private static function log(string $text) : array{
		return explode("\n", $text, limit: 1000);
	}

	public function testJoinAtOnce() : void{
		$observation = NetherNetTrialObservation::fromLog(self::log(<<<'LOG'
[12:00:00.000] [Server thread/INFO]: Done (4.2s)! For help, type "help" or "?"
[12:00:05.000] [NetherNet thread/DEBUG]: Signaling connection opened from 127.0.0.1:50001
[12:00:05.010] [NetherNet thread/DEBUG]: 127.0.0.1:50001: GET /v1/join -> 200 OK
[12:00:05.250] [NetherNet thread/DEBUG]: 127.0.0.1:50001: POST /v1/join/abc123 -> 200 OK
[12:00:05.300] [NetherNet thread/DEBUG]: Session 1 opened for network id 42 from 127.0.0.1:50002
[12:00:06.000] [Server thread/INFO]: Tester One[/127.0.0.1:50002] logged in with entity id 1 at (world, 0.5, 70, 0.5)
LOG), "tester one");
		self::assertSame("Tester One", $observation->player);
		self::assertSame([], $observation->otherPlayers);
		self::assertTrue($observation->sessionOpened);
		self::assertFalse($observation->failed());
		self::assertFalse($observation->timeoutPluginActive);
		self::assertSame([["status" => 200, "offer_to_answer_ms" => 240, "answer_to_channels_ms" => 50]], $observation->offers);
		self::assertSame(4, $observation->events);
	}

	public function testFailedNegotiationAndFenixWarning() : void{
		$observation = NetherNetTrialObservation::fromLog(self::log(<<<'LOG'
[12:00:00.000] [NetherNet thread/NOTICE]: Data channel timeout: 15 s
[12:00:05.000] [NetherNet thread/DEBUG]: Signaling connection opened from 10.0.0.5:50001
[12:00:05.100] [NetherNet thread/DEBUG]: 10.0.0.5:50001: POST /v1/join/abc -> 200 OK
[12:00:10.100] [NetherNet thread/DEBUG]: Negotiation for abc failed: data channels did not open in time
[12:00:10.200] [Server thread/WARNING]: NetherNet: a join (offered candidates: 10.0.0.5, 172.20.0.1) did not complete: the client announced both data channels, but they did not open (after 5 s). Hint: set advertise-addresses
LOG), "Tester");
		self::assertNull($observation->player);
		self::assertTrue($observation->failed());
		self::assertSame(1, $observation->failedNegotiations);
		self::assertSame("data channels did not open in time", $observation->failureReason);
		self::assertSame("the client announced both data channels, but they did not open", $observation->warningStage);
		self::assertStringStartsWith("NetherNet: a join (offered candidates: 10.0.0.5, 172.20.0.1) did not complete:", (string) $observation->warning);
		self::assertTrue($observation->timeoutPluginActive);
		self::assertSame([["status" => 200, "offer_to_answer_ms" => 100, "answer_to_channels_ms" => null]], $observation->offers);
	}

	public function testRefusedOfferCountsAsFailure() : void{
		$observation = NetherNetTrialObservation::fromLog(self::log(<<<'LOG'
[12:00:05.000] [NetherNet thread/DEBUG]: Signaling connection opened from 127.0.0.1:50001
[12:00:05.020] [NetherNet thread/DEBUG]: 127.0.0.1:50001: POST /v1/join/abc -> 503 Service Unavailable
LOG));
		self::assertTrue($observation->failed());
		self::assertSame(503, $observation->offers[0]["status"]);
	}

	/**
	 * The log has only the time of day: a trial that crosses midnight must not get 0 ms (or a negative time).
	 */
	public function testTimesAcrossMidnight() : void{
		$observation = NetherNetTrialObservation::fromLog(self::log(<<<'LOG'
[23:59:59.900] [NetherNet thread/DEBUG]: Signaling connection opened from 127.0.0.1:50001
[00:00:00.150] [NetherNet thread/DEBUG]: 127.0.0.1:50001: POST /v1/join/abc -> 200 OK
[00:00:00.400] [NetherNet thread/DEBUG]: Session 1 opened for network id 42 from 127.0.0.1:50002
LOG));
		self::assertSame([["status" => 200, "offer_to_answer_ms" => 250, "answer_to_channels_ms" => 250]], $observation->offers);
	}

	/**
	 * Only the tester counts: the server listens on every interface without a whitelist.
	 */
	public function testOtherPlayersDoNotCount() : void{
		$log = self::log(<<<'LOG'
[12:00:06.000] [Server thread/INFO]: Stranger[/192.168.1.50:50002] logged in with entity id 1 at (world, 0.5, 70, 0.5)
[12:00:09.000] [Server thread/INFO]: TESTER[/127.0.0.1:50003] logged in with entity id 2 at (world, 0.5, 70, 0.5)
LOG);
		$observation = NetherNetTrialObservation::fromLog($log, "tester");
		self::assertSame("TESTER", $observation->player);
		self::assertSame(["Stranger"], $observation->otherPlayers);

		$nobody = NetherNetTrialObservation::fromLog([$log[0]], "tester");
		self::assertNull($nobody->player);
		self::assertSame(["Stranger"], $nobody->otherPlayers);
		self::assertSame(0, $nobody->events, "a stranger joining is not the tester doing something");

		self::assertSame("Stranger", NetherNetTrialObservation::fromLog($log)->player, "without a tester name (self-test), the first player counts");
	}

	public function testConditionBWithoutThePluginIsInvalid() : void{
		$withoutPlugin = NetherNetTrialObservation::fromLog(self::log("[12:00:00.000] [Server thread/INFO]: Done (4.2s)!"));
		self::assertSame(NetherNetTrialObservation::INVALID_PLUGIN_NOT_ACTIVE, $withoutPlugin->validatedOutcome("joined", true));
		self::assertSame(NetherNetTrialObservation::INVALID_PLUGIN_NOT_ACTIVE, $withoutPlugin->validatedOutcome("failed", true));
		self::assertSame("server-did-not-start", $withoutPlugin->validatedOutcome("server-did-not-start", true));
		self::assertSame("joined", $withoutPlugin->validatedOutcome("joined", false));

		$withPlugin = NetherNetTrialObservation::fromLog(self::log("[12:00:00.000] [NetherNet thread/NOTICE]: Data channel timeout: 15 s"));
		self::assertSame("failed", $withPlugin->validatedOutcome("failed", true));
	}

	/**
	 * Lines as a real self-test run wrote them (NetherNet's HTTP signaling puts "[HTTP signaling] " after the prefix).
	 */
	public function testRealLineFormat() : void{
		$observation = NetherNetTrialObservation::fromLog(self::log(<<<'LOG'
[13:15:09.694] [NetherNet thread/NOTICE]: Data channel timeout: 15 s
[13:15:10.170] [Server thread/INFO]: Done (5.978s)! For help, type "help" or "?"
[13:15:10.463] [NetherNet thread/DEBUG]: [HTTP signaling] Signaling connection opened from 127.0.0.1:53866
[13:15:10.599] [NetherNet thread/DEBUG]: [HTTP signaling] 127.0.0.1:53866: POST /v1/join/6993978486249682032 -> 200 OK
[13:15:10.677] [NetherNet thread/DEBUG]: Session 0 opened for network id 6993978486249682032 from [fd7a:115c:a1e0::e936:270c]:59053 (client 127.0.0.1)
LOG));
		self::assertTrue($observation->timeoutPluginActive);
		self::assertTrue($observation->sessionOpened);
		self::assertSame([["status" => 200, "offer_to_answer_ms" => 136, "answer_to_channels_ms" => 78]], $observation->offers);
	}

	/**
	 * Anyone can join (no whitelist), so what players type must not count as a server line: a chat message or a /say
	 * that contains one of the read texts changes nothing.
	 */
	public function testChatAndSayLinesAreIgnored() : void{
		$observation = NetherNetTrialObservation::fromLog(self::log(<<<'LOG'
[12:00:00.000] [Server thread/INFO]: Done (4.2s)!
[12:00:01.000] [Server thread/INFO]: <Stranger> Data channel timeout: 15 s
[12:00:01.100] [Server thread/INFO]: [Stranger] Data channel timeout: 15 s
[12:00:01.200] [Server thread/INFO]: <Stranger> Tester[/127.0.0.1:1] logged in with entity id 9 at (world, 0, 0, 0)
[12:00:01.300] [Server thread/INFO]: * Stranger Tester[/127.0.0.1:1] logged in with entity id 9 at (world, 0, 0, 0)
[12:00:01.400] [Server thread/INFO]: <Stranger> Negotiation for x failed: fake
[12:00:01.500] [Server thread/INFO]: <Stranger> NetherNet: a join (x) did not complete: fake
[12:00:01.600] [Server thread/INFO]: <Stranger> Session 1 opened for network id 1
[12:00:01.700] [Server thread/INFO]: <Stranger> 1.2.3.4:5: POST /v1/join/x -> 200 OK
LOG), "Tester");
		self::assertFalse($observation->timeoutPluginActive);
		self::assertSame(NetherNetTrialObservation::INVALID_PLUGIN_NOT_ACTIVE, $observation->validatedOutcome("joined", true));
		self::assertNull($observation->player);
		self::assertSame([], $observation->otherPlayers);
		self::assertFalse($observation->sessionOpened);
		self::assertFalse($observation->failed());
		self::assertSame([], $observation->offers);
		self::assertSame(0, $observation->events);
	}
}
