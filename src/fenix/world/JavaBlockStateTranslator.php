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
use function implode;
use function ksort;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * PocketMine-Fenix (experimental): translates the block states and biomes of one Java Edition world, caching every
 * palette entry it has seen, and counts what it could not translate so the import can say so at the end.
 */
final class JavaBlockStateTranslator{
	private const NAMESPACE = "minecraft:";
	private const AIR = ["air" => true, "cave_air" => true, "void_air" => true];
	/** Entries kept in the cache; worlds rarely use more than a few thousand distinct states. */
	private const MAX_CACHE = 65536;

	/** @phpstan-var array<string, array{int, bool}> */
	private array $cache = [];
	/** @phpstan-var array<int, int> Bedrock table state => PocketMine state id */
	private array $stateIds = [];

	private int $waterStateId;

	/** @phpstan-var array<string, int> palette entries per unknown Java block */
	private array $unknownBlocks = [];
	/** @phpstan-var array<string, int> palette entries per Java block PocketMine does not support */
	private array $unsupportedBlocks = [];
	/** @phpstan-var array<string, int> */
	private array $unknownBiomes = [];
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
		}
		if(isset($this->cache[$key])){
			return $this->cache[$key];
		}
		$result = $this->resolve($javaName, $properties, $dataVersion);
		if(count($this->cache) < self::MAX_CACHE){
			$this->cache[$key] = $result;
		}
		return $result;
	}

	/**
	 * @param array<string, string> $properties
	 *
	 * @return array{int, bool}
	 */
	private function resolve(string $javaName, array $properties, int $dataVersion) : array{
		++$this->translatedEntries;
		$name = str_starts_with($javaName, self::NAMESPACE) ? substr($javaName, strlen(self::NAMESPACE)) : null;
		$exact = true;
		$inWater = false;
		$index = $name !== null ? $this->mappings->lookup($name, $properties, $dataVersion, $exact, $inWater) : null;
		if($index === null){
			$this->unknownBlocks[$javaName] = ($this->unknownBlocks[$javaName] ?? 0) + 1;
			return [Block::EMPTY_STATE_ID, false];
		}
		if($exact === false){
			++$this->defaultedEntries;
		}
		$stateId = $this->toStateId($index);
		if($stateId === Block::EMPTY_STATE_ID && $name !== null && !isset(self::AIR[$name])){
			//a block PocketMine does not implement (the table maps it to air)
			$this->unsupportedBlocks[$javaName] = ($this->unsupportedBlocks[$javaName] ?? 0) + 1;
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
			$this->unknownBiomes[$javaName] = ($this->unknownBiomes[$javaName] ?? 0) + 1;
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
			$lines[] = "Blocks PocketMine does not support yet were left out (air, or water if they stood in water); distinct states per block: " . self::top($this->unsupportedBlocks);
		}
		if(count($this->unknownBlocks) > 0){
			$lines[] = "Unknown blocks (not Minecraft " . $this->mappings->getJavaVersion() . " or older, e.g. from mods) became air; distinct states per block: " . self::top($this->unknownBlocks);
		}
		if(count($this->unknownBiomes) > 0){
			$lines[] = "Unknown biomes became plains; sections per biome: " . self::top($this->unknownBiomes);
		}
		if($this->defaultedEntries > 0){
			$lines[] = $this->defaultedEntries . " of " . $this->translatedEntries . " distinct block states had properties this importer does not know; their default values were used";
		}
		return $lines;
	}

	/**
	 * @param array<string, int> $counts
	 */
	private static function top(array $counts, int $limit = 15) : string{
		arsort($counts);
		$parts = [];
		foreach(Utils::stringifyKeys(array_slice($counts, 0, $limit, true)) as $name => $count){
			$parts[] = "$name ($count)";
		}
		return implode(", ", $parts) . (count($counts) > $limit ? " and " . (count($counts) - $limit) . " more" : "");
	}
}
