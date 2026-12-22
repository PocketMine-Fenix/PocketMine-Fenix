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

namespace pocketmine\fenix\multiversion\fixture;

use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Utils;
use function array_flip;
use function array_map;
use function array_slice;
use function chr;
use function explode;
use function file_get_contents;
use function hash;
use function implode;
use function in_array;
use function ksort;
use function sort;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use const PHP_INT_MAX;

/**
 * The bytes every protocol gets for every packet fixture, as short hashes, and the file they are frozen in. Shared by
 * PacketBytesTest and record-packet-bytes.php.
 *
 * The round-trip test cannot see a field that was added without a version check: encoder and decoder agree with each
 * other, but older clients now receive other bytes. Comparing with recorded bytes sees it.
 *
 * File format: a "protocols" line listing the recorded protocols, then one line per packet and case:
 *   PacketName case hash=589-671,818 hash=685-800
 * A range stands for all protocols of the "protocols" line between its two ends.
 *
 * A case is the fixture mode followed by the polymorphic types it was built with, so that a subtype added by upstream
 * makes new cases instead of renumbering the recorded ones.
 */
final class PacketBytes{
	public const FILE = __DIR__ . "/../packet-bytes.hashes";
	public const RECORD_COMMAND = "php tests/phpunit/fenix/multiversion/record-packet-bytes.php";

	private function __construct(){
		//NOOP
	}

	/**
	 * @param int[] $protocols
	 *
	 * @return string[][] case => protocol => hash
	 * @phpstan-param class-string<DataPacket> $class
	 * @phpstan-return array<string, array<int, string>>
	 */
	public static function encode(string $class, array $protocols) : array{
		$factory = PacketFixtures::valueFactory();
		$typePrefix = (new \ReflectionClass(DataPacket::class))->getNamespaceName() . "\\";

		$result = [];
		foreach($protocols as $protocolId){
			foreach(Utils::stringifyKeys(RoundTripRunner::casesFor($class)) as $label => $modeName){
				$pos = strpos($label, "/v");
				$variant = $pos === false ? 0 : (int) substr($label, $pos + 2);
				try{
					$packet = PacketFixtures::build($class, $protocolId, RoundTripRunner::MODES[$modeName], $variant);
					$types = array_map(fn(string $type) => str_replace($typePrefix, "", $type), $factory->getChosenImplementations());
					$writer = new ByteBufferWriter();
					$packet->encode($writer, $protocolId);
					$value = substr(hash("sha256", self::withoutGameVersion($writer->getData())), 0, 12);
				}catch(\Throwable $e){
					//not an error here: a protocol may refuse a case. A change from bytes to a refusal is still a change.
					$types = array_map(fn(string $type) => str_replace($typePrefix, "", $type), $factory->getChosenImplementations());
					$value = "error";
				}
				sort($types);
				$case = implode("+", [$modeName, ...$types]);
				//two variants can pick the same types; they then give the same bytes and share the case
				for($n = 2; ($result[$case][$protocolId] ?? $value) !== $value; ++$n){
					$case = implode("+", [$modeName, ...$types]) . "#$n";
				}
				$result[$case][$protocolId] = $value;
			}
		}
		return $result;
	}

	/**
	 * Some packets carry the current game version by default, which changes with every Minecraft update.
	 */
	private static function withoutGameVersion(string $bytes) : string{
		foreach([ProtocolInfo::MINECRAFT_VERSION_NETWORK, ProtocolInfo::MINECRAFT_VERSION] as $version){
			$bytes = str_replace(chr(strlen($version)) . $version, "<version>", $bytes);
		}
		return $bytes;
	}

	/**
	 * @return string[][][] packet => case => protocol => hash
	 * @phpstan-return array<string, array<string, array<int, string>>>
	 */
	public static function load(string $file = self::FILE) : array{
		$content = @file_get_contents($file);
		if($content === false){
			return [];
		}
		$protocols = [];
		$position = [];
		$result = [];
		foreach(explode("\n", str_replace("\r", "", $content), PHP_INT_MAX) as $line){
			if($line === "" || str_starts_with($line, "#")){
				continue;
			}
			$fields = explode(" ", $line, PHP_INT_MAX);
			if($fields[0] === "protocols"){
				$protocols = array_map(fn(string $p) => (int) $p, array_slice($fields, 1));
				$position = array_flip($protocols);
				continue;
			}
			[$packet, $case] = $fields;
			foreach(array_slice($fields, 2) as $group){
				[$value, $ranges] = explode("=", $group, 2);
				foreach(explode(",", $ranges, PHP_INT_MAX) as $range){
					$ends = explode("-", $range, 2);
					$first = $position[(int) $ends[0]];
					$last = $position[(int) ($ends[1] ?? $ends[0])];
					for($i = $first; $i <= $last; ++$i){
						$result[$packet][$case][$protocols[$i]] = $value;
					}
				}
			}
		}
		return $result;
	}

	/**
	 * @param string[][][] $packets   packet => case => protocol => hash
	 * @param int[]        $protocols all recorded protocols, ascending
	 * @phpstan-param array<string, array<string, array<int, string>>> $packets
	 * @phpstan-param list<int>                                        $protocols
	 */
	public static function format(array $packets, array $protocols) : string{
		$lines = [
			"# Bytes each protocol gets for each packet fixture. Read by PacketBytesTest.",
			"# Do not edit by hand: " . self::RECORD_COMMAND,
			"protocols " . implode(" ", $protocols),
		];
		ksort($packets);
		foreach(Utils::stringifyKeys($packets) as $packet => $cases){
			ksort($cases);
			foreach(Utils::stringifyKeys($cases) as $case => $byProtocol){
				$values = [];
				foreach($protocols as $protocolId){
					if(isset($byProtocol[$protocolId]) && !in_array($byProtocol[$protocolId], $values, true)){
						$values[] = $byProtocol[$protocolId];
					}
				}
				$line = "$packet $case";
				foreach($values as $value){
					$line .= " $value=" . self::ranges($protocols, fn(int $p) => ($byProtocol[$p] ?? null) === $value);
				}
				$lines[] = $line;
			}
		}
		return implode("\n", $lines) . "\n";
	}

	/**
	 * @param int[] $protocols
	 * @phpstan-param list<int>            $protocols
	 * @phpstan-param \Closure(int) : bool $matches
	 */
	private static function ranges(array $protocols, \Closure $matches) : string{
		$ranges = [];
		$first = null;
		foreach($protocols as $i => $protocolId){
			if(!$matches($protocolId)){
				continue;
			}
			$first ??= $protocolId;
			$next = $protocols[$i + 1] ?? null;
			if($next === null || !$matches($next)){
				$ranges[] = $first === $protocolId ? "$first" : "$first-$protocolId";
				$first = null;
			}
		}
		return implode(",", $ranges);
	}
}
