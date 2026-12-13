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
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\data\bedrock\DataDrivenBlockPalette;
use pocketmine\data\bedrock\item\BlockItemIdMap;
use pocketmine\data\bedrock\ItemTagToIdMap;
use pocketmine\data\bedrock\WorldDataVersions;
use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\network\mcpe\convert\BlockTranslator;
use pocketmine\network\mcpe\convert\ItemTranslator;
use pocketmine\network\mcpe\convert\ItemTypeDictionaryFromDataHelper;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Utils;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function implode;
use function intval;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function scandir;
use function str_ends_with;
use function str_replace;
use function strrpos;
use function substr;
use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

/**
 * Every known protocol (accepted and internal) must resolve in every per-protocol table, every data file a table references must
 * exist and parse, and no version-suffixed data file may be left unreferenced.
 *
 * The per-protocol tables are private constants; they are read by reflection so the production classes do not
 * need test-only accessors. When a table does not exist in the codebase under test (e.g. a different upstream
 * layout), the corresponding test is skipped with an explanation instead of failing.
 */
final class ProtocolTableCompletenessTest extends TestCase{

	/**
	 * Version-suffixed data file families that are shipped but not selected per protocol by any table.
	 * These are real gaps, reported as incomplete (see testNoOrphanedDataFiles()).
	 *
	 * @phpstan-var array<string, string> family => reason
	 */
	private const KNOWN_UNSELECTED_FAMILIES = [
		"r12_to_current_block_map" => "Only the unsuffixed file is loaded (world-data upgrade path, not network); the suffixed copies are dead weight.",
	];

	/**
	 * Data file family => per-protocol table that selects its suffix. "since" is the oldest protocol the table must
	 * cover (null = every known protocol), for data that older clients never receive.
	 *
	 * @phpstan-return array<string, array{class: class-string, file: string, index: int|null, since?: int}>
	 */
	private static function tables() : array{
		return [
			"block_id_to_item_id_map" => ["class" => BlockItemIdMap::class, "file" => BedrockDataFiles::BLOCK_ID_TO_ITEM_ID_MAP_JSON, "index" => null],
			//the start game packet carries a data driven block palette since 1.26.50 (see PreSpawnPacketHandler)
			"data_driven_blocks" => ["class" => DataDrivenBlockPalette::class, "file" => BedrockDataFiles::DATA_DRIVEN_BLOCKS_NBT, "index" => null, "since" => ProtocolInfo::PROTOCOL_1_26_50],
			"canonical_block_states" => ["class" => BlockTranslator::class, "file" => BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT, "index" => BlockTranslator::CANONICAL_BLOCK_STATES_PATH],
			"block_state_meta_map" => ["class" => BlockTranslator::class, "file" => BedrockDataFiles::BLOCK_STATE_META_MAP_JSON, "index" => BlockTranslator::BLOCK_STATE_META_MAP_PATH],
			"required_item_list" => ["class" => ItemTypeDictionaryFromDataHelper::class, "file" => BedrockDataFiles::REQUIRED_ITEM_LIST_JSON, "index" => null],
			"item_tags" => ["class" => ItemTagToIdMap::class, "file" => BedrockDataFiles::ITEM_TAGS_JSON, "index" => null],
		];
	}

	/**
	 * Returns protocol => file suffix for a table, or null if the table does not exist in this codebase.
	 *
	 * @phpstan-param class-string $class
	 * @phpstan-return array<int, string>|null
	 */
	private static function readSuffixTable(string $class, ?int $index) : ?array{
		$reflect = new \ReflectionClass($class);
		if(!$reflect->hasConstant("PATHS")){
			return null;
		}
		$paths = $reflect->getConstant("PATHS");
		self::assertIsArray($paths, "$class::PATHS must be an array");
		$result = [];
		foreach(Utils::promoteKeys($paths) as $protocolId => $entry){
			$suffix = $index === null ? $entry : (is_array($entry) ? ($entry[$index] ?? null) : null);
			self::assertIsInt($protocolId, "$class::PATHS keys must be protocol IDs");
			self::assertIsString($suffix, "$class::PATHS[$protocolId]" . ($index !== null ? "[$index]" : "") . " must be a string suffix");
			$result[$protocolId] = $suffix;
		}
		return $result;
	}

	/**
	 * @phpstan-param array{since?: int} $table
	 * @phpstan-return list<int>
	 */
	private static function requiredProtocols(array $table) : array{
		$since = $table["since"] ?? null;
		return array_values(array_filter(KnownProtocols::all(), static fn(int $protocolId) : bool => $since === null || $protocolId >= $since));
	}

	private static function suffixedPath(string $basePath, string $suffix) : string{
		$extension = substr($basePath, (int) strrpos($basePath, "."));
		return str_replace($extension, $suffix . $extension, $basePath);
	}

	/**
	 * @phpstan-return \Generator<string, array{string}, void, void>
	 */
	public static function familyProvider() : \Generator{
		foreach(Utils::stringifyKeys(self::tables()) as $family => $_){
			yield $family => [$family];
		}
	}

	/**
	 * @dataProvider familyProvider
	 */
	public function testEveryAcceptedProtocolResolvesToAParsableFile(string $family) : void{
		$table = self::tables()[$family];
		$suffixes = self::readSuffixTable($table["class"], $table["index"]);
		if($suffixes === null){
			self::markTestSkipped("{$table["class"]} has no PATHS table in this codebase");
		}

		$required = self::requiredProtocols($table);
		$missing = array_values(array_diff($required, array_keys($suffixes)));
		self::assertSame([], $missing, "{$table["class"]}::PATHS has no entry for protocol(s) " . implode(", ", $missing) . " ($family)");

		$extra = array_values(array_diff(array_keys($suffixes), KnownProtocols::all()));
		self::assertSame([], $extra, "{$table["class"]}::PATHS has entries for protocol(s) ProtocolInfo does not know: " . implode(", ", $extra));

		$parsed = [];
		foreach($required as $protocolId){
			$path = self::suffixedPath($table["file"], $suffixes[$protocolId]);
			self::assertFileExists($path, "$family for protocol $protocolId resolves to a missing file");
			if(isset($parsed[$path])){
				continue;
			}
			$contents = Filesystem::fileGetContents($path);
			try{
				if(str_ends_with($path, ".nbt")){
					$tags = (new NetworkNbtSerializer())->readMultiple($contents);
					self::assertNotEmpty($tags, basename($path) . " contains no NBT tags");
				}else{
					$decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
					self::assertIsArray($decoded, basename($path) . " is not a JSON object/array");
					self::assertNotEmpty($decoded, basename($path) . " is empty");
				}
			}catch(\Throwable $e){
				self::fail(basename($path) . " (protocol $protocolId) does not parse: " . $e->getMessage());
			}
			$parsed[$path] = true;
		}
	}

	/**
	 * Suffix tables must be "monotonic": once a protocol uses the unsuffixed (newest) data, every newer
	 * protocol must too, and suffixes must never go back to an older version.
	 *
	 * @dataProvider familyProvider
	 */
	public function testSuffixesFollowProtocolOrder(string $family) : void{
		$table = self::tables()[$family];
		$suffixes = self::readSuffixTable($table["class"], $table["index"]);
		if($suffixes === null){
			self::markTestSkipped("{$table["class"]} has no PATHS table in this codebase");
		}
		$previous = null;
		foreach(KnownProtocols::all() as $protocolId){
			$suffix = $suffixes[$protocolId] ?? null;
			if($suffix === null){
				continue; //reported by the resolution test
			}
			if($previous !== null){
				self::assertGreaterThanOrEqual(self::suffixRank($previous[1]), self::suffixRank($suffix),
					"$family: protocol $protocolId uses data '$suffix' which is older than '{$previous[1]}' used by protocol {$previous[0]}");
			}
			$previous = [$protocolId, $suffix];
		}
	}

	/**
	 * Comparable rank for a "-1.21.40" style suffix; the unsuffixed (current) data ranks highest.
	 */
	private static function suffixRank(string $suffix) : int{
		if($suffix === ""){
			return PHP_INT_MAX;
		}
		self::assertSame(1, preg_match('/^-(\d+)\.(\d+)\.(\d+)$/', $suffix, $m), "unexpected suffix format '$suffix'");
		return ((int) $m[1] << 32) | ((int) $m[2] << 16) | (int) $m[3];
	}

	public function testItemSchemaIdResolvesForEveryProtocol() : void{
		$previous = null;
		foreach(KnownProtocols::all() as $protocolId){
			try{
				$schemaId = ItemTranslator::getItemSchemaId($protocolId);
			}catch(\UnhandledMatchError $e){
				self::fail("ItemTranslator::getItemSchemaId() has no match arm for protocol $protocolId");
			}
			self::assertGreaterThan(0, $schemaId);
			if($previous !== null){
				self::assertGreaterThanOrEqual($previous[1], $schemaId, "item schema ID for protocol $protocolId is older than for protocol {$previous[0]}");
			}
			$previous = [$protocolId, $schemaId];
		}
	}

	/**
	 * World data versions follow world-format changes, not every protocol bump, so they may lag behind the newest
	 * protocol; they must never point past it or at a protocol the server does not know.
	 */
	public function testWorldDataVersionsAreKnownAndNotNewerThanNewestProtocol() : void{
		self::assertContains(WorldDataVersions::NETWORK, KnownProtocols::all(), "WorldDataVersions::NETWORK is not a protocol ProtocolInfo knows");
		self::assertLessThanOrEqual(ProtocolInfo::CURRENT_PROTOCOL, WorldDataVersions::NETWORK);

		$newest = array_map(intval(...), explode(".", ProtocolInfo::MINECRAFT_VERSION_NETWORK, 4));
		$lastOpenedIn = WorldDataVersions::LAST_OPENED_IN;
		self::assertLessThanOrEqual($newest, [$lastOpenedIn[0], $lastOpenedIn[1], $lastOpenedIn[2]],
			"WorldDataVersions::LAST_OPENED_IN is newer than ProtocolInfo::MINECRAFT_VERSION_NETWORK (" . ProtocolInfo::MINECRAFT_VERSION_NETWORK . ")");
	}

	public function testEveryBedrockDataFileConstantExists() : void{
		$missing = [];
		foreach(Utils::stringifyKeys((new \ReflectionClass(BedrockDataFiles::class))->getConstants()) as $name => $path){
			if(is_string($path) && !file_exists($path)){
				$missing[] = "$name => $path";
			}
		}
		self::assertSame([], $missing, "BedrockDataFiles constants point at missing files");
	}

	/**
	 * Every version-suffixed file in the data directory must be selected by some per-protocol table.
	 */
	public function testNoOrphanedDataFiles() : void{
		$dataDir = dirname(BedrockDataFiles::CANONICAL_BLOCK_STATES_NBT);
		$files = scandir($dataDir);
		self::assertIsArray($files);

		$referenced = [];
		foreach(Utils::stringifyKeys(self::tables()) as $family => $table){
			$suffixes = self::readSuffixTable($table["class"], $table["index"]);
			if($suffixes === null){
				self::markTestSkipped("{$table["class"]} has no PATHS table in this codebase");
			}
			foreach(array_unique($suffixes) as $suffix){
				$referenced[basename(self::suffixedPath($table["file"], $suffix))] = true;
			}
		}

		$orphans = [];
		$knownOrphans = [];
		foreach($files as $file){
			if(preg_match('/^([a-z0-9_]+)-(\d+\.\d+\.\d+)\.[a-z]+$/', $file, $m) !== 1 || isset($referenced[$file])){
				continue;
			}
			if(isset(self::KNOWN_UNSELECTED_FAMILIES[$m[1]])){
				$knownOrphans[$m[1]][] = $file;
			}else{
				$orphans[] = $file;
			}
		}
		self::assertSame([], $orphans, "Version-suffixed data files that no per-protocol table references (dead data, or a missing table entry): " . implode(", ", $orphans));

		if(count($knownOrphans) > 0){
			$lines = [];
			foreach($knownOrphans as $family => $list){
				$lines[] = "$family (" . count($list) . " files): " . self::KNOWN_UNSELECTED_FAMILIES[$family];
			}
			self::markTestIncomplete("KNOWN GAP: shipped per-version data that no table selects:\n" . implode("\n", $lines));
		}
	}
}
