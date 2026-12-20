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

namespace pocketmine\fenix\world;

use pocketmine\block\Block;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\data\bedrock\block\BlockStateNames;
use pocketmine\nbt\tag\IntTag;
use pocketmine\utils\Utils;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function array_slice;
use function arsort;
use function count;
use function hash;
use function implode;
use function ksort;
use function preg_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * PocketMine-Fenix (experimental): translates the block states and biomes of one Java Edition world, caching the
 * palette entries of known blocks, and counts what it could not translate so the import can say so at the end.
 *
 * Names and property values come from the world file and are untrusted (up to 32 KiB each). Only known blocks with a
 * short key are cached, at most MAX_REPORTED_NAMES names are kept per report (shortened and stripped of control
 * characters), and everything beyond that is only counted.
 */
final class JavaBlockStateTranslator{
	private const NAMESPACE = "minecraft:";
	private const AIR = ["air" => true, "cave_air" => true, "void_air" => true];
	/** Entries kept in the cache; worlds rarely use more than a few thousand distinct states. */
	private const MAX_CACHE = 16384;
	/** Longest cache key kept (name and properties); longer keys are translated every time. */
	private const MAX_CACHE_KEY = 256;
	/** Distinct names kept per report; the rest are only counted. */
	public const MAX_REPORTED_NAMES = 64;
	/** Longest name shown in the log. */
	private const MAX_REPORTED_NAME_LENGTH = 64;

	/** @phpstan-var array<string, array{int, bool}> */
	private array $cache = [];
	/** @phpstan-var array<int, int> Bedrock table state => PocketMine state id */
	private array $stateIds = [];

	private int $waterStateId;

	/** @phpstan-var array<string, int> palette entries per unknown Java block */
	private array $unknownBlocks = [];
	private int $moreUnknownBlocks = 0;
	/** @phpstan-var array<string, int> palette entries per Java block PocketMine does not support */
	private array $unsupportedBlocks = [];
	private int $moreUnsupportedBlocks = 0;
	/** @phpstan-var array<string, int> */
	private array $unknownBiomes = [];
	private int $moreUnknownBiomes = 0;
	private int $defaultedEntries = 0;
	private int $translatedEntries = 0;

	public function __construct(
		private JavaBlockMappings $mappings
	){
		$this->waterStateId = GlobalBlockStateHandlers::getDeserializer()->deserialize(BlockStateData::current("minecraft:water", [
			BlockStateNames::LIQUID_DEPTH => new IntTag(0)
		]));
	}

	public function getWaterStateId() : int{
		return $this->waterStateId;
	}

	/**
	 * @param array<string, string> $properties
	 *
	 * @return array{int, bool} PocketMine state id, and whether the block also stands in water
	 */
	public function translate(string $javaName, array $properties, int $dataVersion) : array{
		$key = $javaName . "\0" . $dataVersion;
		ksort($properties);
		foreach(Utils::stringifyKeys($properties) as $property => $value){
			$key .= "\0" . $property . "=" . $value;
			if(strlen($key) > self::MAX_CACHE_KEY){
				break; //too long to cache anyway
			}
		}
		$cacheable = strlen($key) <= self::MAX_CACHE_KEY;
		if($cacheable && isset($this->cache[$key])){
			return $this->cache[$key];
		}
		$result = $this->resolve($javaName, $properties, $dataVersion, $known);
		if($known === true && $cacheable && count($this->cache) < self::MAX_CACHE){
			$this->cache[$key] = $result;
		}
		return $result;
	}

	/**
	 * Counts a name for a report, keeping at most MAX_REPORTED_NAMES names in $counts.
	 *
	 * @phpstan-param array<string, int> $counts
	 */
	private static function count(array &$counts, int &$more, string $name) : void{
		$name = self::printable($name);
		if(isset($counts[$name]) || count($counts) < self::MAX_REPORTED_NAMES){
			$counts[$name] = ($counts[$name] ?? 0) + 1;
		}else{
			++$more;
		}
	}

	/**
	 * A name as it may appear in the log: printable ASCII only, and long names shortened (with a hash, so different
	 * long names stay apart).
	 */
	public static function printable(string $name) : string{
		$clean = (string) preg_replace('/[^\x20-\x7e]/', "?", strlen($name) > 4 * self::MAX_REPORTED_NAME_LENGTH ? substr($name, 0, 4 * self::MAX_REPORTED_NAME_LENGTH) : $name);
		if(strlen($name) <= self::MAX_REPORTED_NAME_LENGTH){
			return $clean;
		}
		return substr($clean, 0, self::MAX_REPORTED_NAME_LENGTH - 12) . "...#" . substr(hash("sha256", $name), 0, 8);
	}

	/**
	 * @param array<string, string> $properties
	 * @param bool|null             $known      set to whether the block is a known Java block
	 * @param-out bool              $known
	 *
	 * @return array{int, bool}
	 */
	private function resolve(string $javaName, array $properties, int $dataVersion, ?bool &$known = null) : array{
		$known = false;
		++$this->translatedEntries;
		$name = str_starts_with($javaName, self::NAMESPACE) ? substr($javaName, strlen(self::NAMESPACE)) : null;
		$exact = true;
		$inWater = false;
		$index = $name !== null ? $this->mappings->lookup($name, $properties, $dataVersion, $exact, $inWater) : null;
		if($index === null){
			self::count($this->unknownBlocks, $this->moreUnknownBlocks, $javaName);
			return [Block::EMPTY_STATE_ID, false];
		}
		$known = true;
		if($exact === false){
			++$this->defaultedEntries;
		}
		$stateId = $this->toStateId($index);
		if($stateId === Block::EMPTY_STATE_ID && $name !== null && !isset(self::AIR[$name])){
			//a block PocketMine does not implement (the table maps it to air)
			self::count($this->unsupportedBlocks, $this->moreUnsupportedBlocks, $javaName);
		}
		return [$stateId, $inWater === true];
	}

	private function toStateId(int $index) : int{
		if(isset($this->stateIds[$index])){
			return $this->stateIds[$index];
		}
		try{
			$upgraded = GlobalBlockStateHandlers::getUpgrader()->getBlockStateUpgrader()->upgrade($this->mappings->getBedrockState($index));
			$stateId = GlobalBlockStateHandlers::getDeserializer()->deserialize($upgraded);
		}catch(BlockStateDeserializeException){
			//the table is checked against the current Bedrock data, so this only happens after a Bedrock update
			$stateId = Block::EMPTY_STATE_ID;
		}
		return $this->stateIds[$index] = $stateId;
	}

	public function translateBiome(string $javaName) : int{
		$name = str_starts_with($javaName, self::NAMESPACE) ? substr($javaName, strlen(self::NAMESPACE)) : null;
		$id = $name !== null ? $this->mappings->biome($name) : null;
		if($id === null){
			self::count($this->unknownBiomes, $this->moreUnknownBiomes, $javaName);
			return BiomeIds::PLAINS;
		}
		return $id;
	}

	/**
	 * What could not be translated exactly, as log lines (empty if everything was translated).
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function summary() : array{
		$lines = [];
		if(count($this->unsupportedBlocks) > 0){
			$lines[] = "Blocks PocketMine does not support yet were left out (air, or water if they stood in water); palette entries per block: " . self::top($this->unsupportedBlocks, $this->moreUnsupportedBlocks);
		}
		if(count($this->unknownBlocks) > 0){
			$lines[] = "Unknown blocks (not Minecraft " . $this->mappings->getJavaVersion() . " or older, e.g. from mods) became air; palette entries per block: " . self::top($this->unknownBlocks, $this->moreUnknownBlocks);
		}
		if(count($this->unknownBiomes) > 0){
			$lines[] = "Unknown biomes became plains; palette entries per biome: " . self::top($this->unknownBiomes, $this->moreUnknownBiomes);
		}
		if($this->defaultedEntries > 0){
			$lines[] = $this->defaultedEntries . " of " . $this->translatedEntries . " translated block states had properties this importer does not know; their default values were used";
		}
		return $lines;
	}

	/**
	 * @param array<string, int> $counts
	 */
	private static function top(array $counts, int $notKept, int $limit = 15) : string{
		arsort($counts);
		$parts = [];
		foreach(Utils::stringifyKeys(array_slice($counts, 0, $limit, true)) as $name => $count){
			$parts[] = "$name ($count)";
		}
		$moreNames = count($counts) - count($parts);
		$suffix = $moreNames > 0 ? " and $moreNames more" : "";
		if($notKept > 0){
			$suffix .= " (plus $notKept palette entries of further names)";
		}
		return implode(", ", $parts) . $suffix;
	}
}
