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

namespace pocketmine\fenix\multiversion\fixture;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\PacketPool;
use function bin2hex;
use function get_class;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function usort;

/**
 * Shared by the PHPUnit round-trip test and the coverage report script.
 *
 * A round trip is: build fixture -> encode(P) -> decode(P) into a fresh instance -> encode(P) again,
 * then require identical bytes and a fully consumed buffer.
 */
final class RoundTripRunner{
	/**
	 * Prefix of run() results for cases the encoder deliberately refuses on this protocol (for example an item
	 * stack request action or an item descriptor kind that only exists in other versions). Such a case cannot be
	 * represented on the wire of that protocol at all, so it is not a failure; it is counted as not applicable.
	 */
	public const NOT_APPLICABLE_PREFIX = "n/a: ";

	public static function isNotApplicable(?string $result) : bool{
		return $result !== null && str_starts_with($result, self::NOT_APPLICABLE_PREFIX);
	}

	/**
	 * Only the explicit "X is not supported by (this) protocol" refusals qualify; any other encoder error stays a failure.
	 */
	private static function isProtocolRefusal(\InvalidArgumentException $e) : bool{
		return preg_match('/\bis not supported by (this )?protocol\b/i', $e->getMessage()) === 1;
	}

	public const MODES = [
		"zero" => ValueFactory::MODE_ZERO,
		"sample" => ValueFactory::MODE_SAMPLE,
		"rich" => ValueFactory::MODE_RICH,
	];

	/**
	 * @return string[] packet classes registered in the pool, sorted by short name
	 * @phpstan-return list<class-string<DataPacket>>
	 */
	public static function poolPackets() : array{
		$classes = [];
		foreach(PacketPool::getInstance()->getAll() as $packet){
			if($packet instanceof DataPacket){
				$classes[] = get_class($packet);
			}
		}
		usort($classes, fn(string $a, string $b) => self::shortName($a) <=> self::shortName($b));
		return $classes;
	}

	/**
	 * @phpstan-param class-string $class
	 */
	public static function shortName(string $class) : string{
		return (new \ReflectionClass($class))->getShortName();
	}

	/**
	 * @return string[] case label => mode name, e.g. "sample/v2" => "sample"
	 * @phpstan-param class-string<DataPacket> $class
	 * @phpstan-return array<string, string>
	 */
	public static function casesFor(string $class) : array{
		$variants = PacketFixtures::variantCount($class);
		$cases = ["zero" => "zero"];
		foreach(["sample", "rich"] as $mode){
			for($v = 0; $v < $variants; ++$v){
				$cases[$variants === 1 ? $mode : "$mode/v$v"] = $mode;
			}
		}
		return $cases;
	}

	/**
	 * Runs one round trip and returns null on success, or a description of the failure.
	 *
	 * @phpstan-param class-string<DataPacket> $class
	 */
	public static function run(string $class, int $protocolId, string $caseLabel) : ?string{
		[$modeName, $variant] = self::parseCase($caseLabel);
		try{
			$packet = PacketFixtures::build($class, $protocolId, self::MODES[$modeName], $variant);
		}catch(\Throwable $e){
			return "fixture: cannot build instance: " . self::describe($e);
		}

		try{
			$writer = new ByteBufferWriter();
			$packet->encode($writer, $protocolId);
			$first = $writer->getData();
		}catch(\InvalidArgumentException $e){
			if(self::isProtocolRefusal($e)){
				return self::NOT_APPLICABLE_PREFIX . $e->getMessage();
			}
			return "encode: " . self::describe($e);
		}catch(\Throwable $e){
			return "encode: " . self::describe($e);
		}

		try{
			$reader = new ByteBufferReader($first);
			$decoded = (new \ReflectionClass($class))->newInstance();
			$decoded->decode($reader, $protocolId);
		}catch(\Throwable $e){
			return "decode: " . self::describe($e);
		}
		$unread = $reader->getUnreadLength();

		try{
			$writer = new ByteBufferWriter();
			$decoded->encode($writer, $protocolId);
			$second = $writer->getData();
		}catch(\Throwable $e){
			return "re-encode of decoded packet: " . self::describe($e);
		}

		if($unread !== 0){
			return "decode left $unread of " . strlen($first) . " bytes unread (encoder writes a field the decoder does not read)";
		}
		if($first !== $second){
			$offset = 0;
			while($offset < strlen($first) && $offset < strlen($second) && $first[$offset] === $second[$offset]){
				++$offset;
			}
			return "bytes differ after decode+re-encode (" . strlen($first) . " vs " . strlen($second) . " bytes, first difference at offset $offset: " .
				bin2hex(substr($first, $offset, 8)) . " vs " . bin2hex(substr($second, $offset, 8)) . ")";
		}
		return null;
	}

	/**
	 * @phpstan-return array{string, int}
	 */
	private static function parseCase(string $caseLabel) : array{
		$pos = strpos($caseLabel, "/v");
		if($pos === false){
			return [$caseLabel, 0];
		}
		return [substr($caseLabel, 0, $pos), (int) substr($caseLabel, $pos + 2)];
	}

	private static function describe(\Throwable $e) : string{
		$message = (new \ReflectionClass($e))->getShortName() . ": " . $e->getMessage();
		$previous = $e->getPrevious();
		if($previous !== null && $previous->getMessage() !== $e->getMessage()){
			$message .= " (caused by " . (new \ReflectionClass($previous))->getShortName() . ": " . $previous->getMessage() . ")";
		}
		return $message;
	}
}
