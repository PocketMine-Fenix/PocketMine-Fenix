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
use pocketmine\fenix\multiversion\fixture\PacketBytes;
use pocketmine\fenix\multiversion\fixture\RoundTripRunner;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\utils\Utils;
use function array_keys;
use function count;
use function implode;
use function sort;

/**
 * For every packet in the pool: every protocol still gets the bytes recorded in packet-bytes.hashes. Packets, cases and
 * protocols that are not recorded yet are reported as incomplete, not as failures, so that a new Minecraft version does
 * not turn the build red by itself. See {@see PacketBytes}.
 */
final class PacketBytesTest extends TestCase{

	/**
	 * @var string[][][]|null
	 * @phpstan-var array<string, array<string, array<int, string>>>|null
	 */
	private static ?array $recorded = null;

	/**
	 * @return string[][][]
	 * @phpstan-return array<string, array<string, array<int, string>>>
	 */
	private static function recorded() : array{
		return self::$recorded ??= PacketBytes::load();
	}

	/**
	 * @phpstan-return \Generator<string, array{class-string<DataPacket>}, void, void>
	 */
	public static function packetProvider() : \Generator{
		foreach(RoundTripRunner::poolPackets() as $class){
			yield RoundTripRunner::shortName($class) => [$class];
		}
	}

	/**
	 * @dataProvider packetProvider
	 * @phpstan-param class-string<DataPacket> $class
	 */
	public function testBytesUnchanged(string $class) : void{
		$packet = RoundTripRunner::shortName($class);
		$recorded = self::recorded()[$packet] ?? [];

		$changedProtocols = [];
		$changedCases = [];
		$notRecorded = [];
		foreach(Utils::stringifyKeys(PacketBytes::encode($class, KnownProtocols::all())) as $case => $byProtocol){
			foreach($byProtocol as $protocolId => $value){
				$before = $recorded[$case][$protocolId] ?? null;
				if($before === null){
					$notRecorded[$protocolId] = true;
				}elseif($before !== $value){
					$changedProtocols[$protocolId] = true;
					$changedCases[$case] = true;
				}
			}
		}

		$changed = array_keys($changedProtocols);
		sort($changed);
		self::assertSame([], $changed,
			"$packet: protocol(s) " . implode(", ", $changed) . " now get other bytes than recorded (case(s) " . implode(", ", array_keys($changedCases)) . ").\n" .
			"Either upstream corrected this packet, or a field was added without a version check and older clients are now broken.\n" .
			"Once you know the change is right, accept it with: " . PacketBytes::RECORD_COMMAND
		);

		if(count($notRecorded) > 0){
			$new = array_keys($notRecorded);
			sort($new);
			self::markTestIncomplete("$packet: not recorded yet for protocol(s) " . implode(", ", $new) . ". To cover it: " . PacketBytes::RECORD_COMMAND);
		}
	}

	/**
	 * Without this, a missing or emptied file would leave every packet merely incomplete.
	 */
	public function testBytesAreRecorded() : void{
		self::assertGreaterThan(100, count(self::recorded()), "packet-bytes.hashes is missing or incomplete; restore it, or " . PacketBytes::RECORD_COMMAND);
	}
}
