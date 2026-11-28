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

namespace pocketmine\fenix\multiversion;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\fenix\multiversion\fixture\RoundTripRunner;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Utils;
use function array_diff_key;
use function array_keys;
use function count;
use function getenv;
use function implode;

/**
 * For every packet in the pool and every known protocol ({@see KnownProtocols}): build representative
 * instances (see {@see fixture\PacketFixtures}), encode for that protocol, decode with the same protocol,
 * re-encode, and require identical bytes and a fully consumed buffer.
 *
 * One test per packet x protocol; each runs every case (zero / sample / rich, times every polymorphic variant).
 * Protocols added to ProtocolInfo later are covered automatically.
 */
final class PacketRoundTripTest extends TestCase{

	/**
	 * Packets that cannot be covered yet, with the reason. Kept visible on purpose: every entry is a hole in
	 * the safety net. Each one is reported as "skipped" for every protocol.
	 *
	 * @return string[] short class name => reason
	 * @phpstan-return array<string, string>
	 */
	public static function skippedPackets() : array{
		return [
			//currently empty: every packet in the pool builds and round-trips (modulo KnownPacketBugs)
		];
	}

	/**
	 * @phpstan-return \Generator<string, array{class-string<DataPacket>, int}, void, void>
	 */
	public static function packetProtocolProvider() : \Generator{
		foreach(RoundTripRunner::poolPackets() as $class){
			foreach(KnownProtocols::all() as $protocolId){
				yield RoundTripRunner::shortName($class) . "@" . $protocolId => [$class, $protocolId];
			}
		}
	}

	/**
	 * @dataProvider packetProtocolProvider
	 * @phpstan-param class-string<DataPacket> $class
	 */
	public function testRoundTrip(string $class, int $protocolId) : void{
		$shortName = RoundTripRunner::shortName($class);
		$skipped = self::skippedPackets();
		if(isset($skipped[$shortName])){
			self::markTestSkipped("$shortName is on the skip list: " . $skipped[$shortName]);
		}

		$failures = [];
		$known = [];
		$modesWithKnownBug = [];
		$modesStillFailing = [];
		foreach(Utils::stringifyKeys(RoundTripRunner::casesFor($class)) as $caseLabel => $modeName){
			$failure = RoundTripRunner::run($class, $protocolId, $caseLabel);
			if(RoundTripRunner::isNotApplicable($failure)){
				$failure = null;
			}
			$bug = KnownPacketBugs::find($shortName, $modeName, $protocolId);
			if($bug !== null){
				$modesWithKnownBug[$modeName] = true;
			}
			if($failure === null){
				continue;
			}
			if($bug !== null){
				$known[$bug][] = "[$caseLabel] $failure";
				$modesStillFailing[$modeName] = true;
			}else{
				$failures[] = "[$caseLabel] $failure";
			}
		}

		self::assertSame([], $failures, "$shortName round trip failed for protocol $protocolId:\n" . implode("\n", $failures));

		//a known bug may only affect some variants of a mode; it is stale once no case of that mode fails
		$stale = array_keys(array_diff_key($modesWithKnownBug, $modesStillFailing));
		if(count($stale) > 0 && getenv("MULTIVERSION_STRICT_KNOWN_BUGS") === "1"){
			self::fail("$shortName@$protocolId: KnownPacketBugs entry no longer reproduces for mode(s) " . implode(", ", $stale) . "; remove or narrow it");
		}

		if(count($known) > 0){
			$lines = [];
			foreach(Utils::stringifyKeys($known) as $reason => $cases){
				$lines[] = "KNOWN BUG: $reason\n  " . implode("\n  ", $cases);
			}
			self::markTestIncomplete("$shortName@$protocolId:\n" . implode("\n", $lines));
		}
	}

	public function testEveryAcceptedProtocolIsCovered() : void{
		self::assertContains(ProtocolInfo::CURRENT_PROTOCOL, ProtocolInfo::ACCEPTED_PROTOCOL);
		self::assertGreaterThan(100, count(RoundTripRunner::poolPackets()), "packet pool unexpectedly small");
	}

	public function testSkipListOnlyNamesPoolPackets() : void{
		$names = [];
		foreach(RoundTripRunner::poolPackets() as $class){
			$names[] = RoundTripRunner::shortName($class);
		}
		foreach(Utils::stringifyKeys(self::skippedPackets()) as $name => $reason){
			self::assertContains($name, $names, "SKIPPED_PACKETS lists $name, which is not in the packet pool");
		}
		foreach(KnownPacketBugs::all() as $bug){
			self::assertContains($bug["packet"], $names, "KnownPacketBugs lists {$bug["packet"]}, which is not in the packet pool");
		}
	}
}
