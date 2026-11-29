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

/**
 * PocketMine-Fenix: generates resources/fenix-java/java-blocks.nbt, the table the Java Edition world importer uses to
 * translate Java block states and biomes to Bedrock (see resources/fenix-java/SOURCES.md).
 *
 * Usage: php build/fenix-java-mappings.php <sources directory>
 *
 * The sources directory holds the pinned inputs, which are not part of the repository:
 *   geyser/blocks.nbt, geyser/biomes.json              GeyserMC/mappings at GEYSER_COMMIT
 *   mcdata/<version>/blocks.json for every version in VERSIONS, mcdata/protocolVersions.json
 *                                                      PrismarineJS/minecraft-data at MINECRAFT_DATA_COMMIT
 *
 * Geyser's blocks.nbt is a list indexed by Java block state id, without Java names. minecraft-data's blocks.json of
 * the same Java version gives every block with its first state id and its properties; Java numbers the states of a
 * block in property order, the last property changing fastest. Both are checked against each other: the state
 * counts must be equal and a few states with a known meaning must map as expected. Every Bedrock state is passed
 * through PocketMine's block state upgrader and must deserialize on the current Bedrock data. States of blocks that
 * PocketMine does not implement (pistons, dispensers, kelp, sculk, ...) become air and are listed in the table, so
 * that the importer can say what it left out.
 */

namespace pocketmine\build\fenix_java_mappings;

use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntArrayTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\utils\Filesystem;
use pocketmine\utils\Utils;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function array_diff;
use function array_keys;
use function array_map;
use function array_search;
use function array_values;
use function count;
use function dirname;
use function fwrite;
use function gzdecode;
use function hash_file;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function zlib_encode;
use const JSON_THROW_ON_ERROR;
use const STDERR;
use const ZLIB_ENCODING_GZIP;

require dirname(__DIR__) . '/vendor/autoload.php';

const FORMAT_VERSION = 2;
/** The Java version the table translates; Geyser and minecraft-data must both describe it. */
const JAVA_VERSION = "26.1";
/** Patch releases of JAVA_VERSION share its block registry; worlds up to the last of them are accepted. */
const LAST_PATCH_RELEASE = "26.1.2";
const GEYSER_COMMIT = "021e45045e00bb65d73477c01052276caf9bf92a";
const MINECRAFT_DATA_COMMIT = "00cce56d0312a2d2d667a1a276e0a445fadc382c";
/**
 * Bedrock version Geyser's states are read as, before PocketMine's upgrader brings them to the current data. Geyser's
 * states lack properties that PocketMine's newer data expects (for example redstone_wire's redstone_east), which the
 * upgrader adds when the state is read as PocketMine's own version. Reading them as any version from 1.20.80 to
 * 1.21.60 gave the same result (checked when the table was generated).
 */
const GEYSER_BEDROCK_VERSION = BlockStateData::CURRENT_VERSION;

/**
 * Java versions whose block registry differs from the previous one (minecraft-data folders), oldest first. Every
 * block that disappears between two of them must be explained in RENAMES or REMOVED.
 */
const VERSIONS = ["1.18", "1.19", "1.19.2", "1.19.3", "1.19.4", "1.20", "1.20.2", "1.20.3", "1.20.4", "1.20.5", "1.21.1", "1.21.3", "1.21.4", "1.21.5", "1.21.6", "1.21.8", "1.21.9", "1.21.11", JAVA_VERSION];

/** Java blocks that were renamed: old name => new name, applied to worlds older than the version that renamed it. */
const RENAMES = [
	"grass" => "short_grass", //1.20.3
	"chain" => "iron_chain", //1.21.9
];
/**
 * Java blocks that were removed without a replacement (none so far).
 *
 * @return string[]
 * @phpstan-return list<string>
 */
function removedBlocks() : array{
	return [];
}

/**
 * Property values that were renamed; only used for chunks saved before the Java version in which the change happened.
 * block => [Java version of the change, [old property => [old value => [new property, new value]]]]
 */
const PROPERTY_RENAMES = [
	//creaking_heart's active=true|false became creaking_heart_state=awake|uprooted (plus "dormant")
	"creaking_heart" => ["1.21.5", ["active" => ["true" => ["creaking_heart_state", "awake"], "false" => ["creaking_heart_state", "uprooted"]]]],
];

/**
 * Java blocks that always stand in water, which Bedrock stores as water in the second block layer (Java has no
 * waterlogged property for them).
 */
const ALWAYS_IN_WATER = ["seagrass", "tall_seagrass", "kelp", "kelp_plant", "bubble_column"];

function fail(string $message) : never{
	fwrite(STDERR, "fenix-java-mappings: $message\n");
	exit(1);
}

/**
 * @return mixed[]
 */
function readJson(string $path) : array{
	$data = json_decode(Filesystem::fileGetContents($path), true, flags: JSON_THROW_ON_ERROR);
	if(!is_array($data)){
		fail("$path is not a JSON array or object");
	}
	return $data;
}

/**
 * @return list<string>
 */
function propertyValues(mixed $state) : array{
	if(!is_array($state) || !isset($state["name"], $state["type"]) || !is_string($state["name"])){
		fail("unexpected block property " . json_encode($state));
	}
	if($state["type"] === "bool"){
		return ["true", "false"]; //Java's BooleanProperty order
	}
	$values = $state["values"] ?? null;
	if(!is_array($values) || count($values) === 0){
		fail("property " . $state["name"] . " has no values");
	}
	return array_values(array_map(fn(mixed $v) : string => is_string($v) || is_int($v) ? (string) $v : fail("bad property value"), $values));
}

/**
 * @return list<string>
 */
function readBlockNames(string $path) : array{
	$names = [];
	foreach(readJson($path) as $block){
		$name = is_array($block) ? ($block["name"] ?? null) : null;
		$names[] = is_string($name) ? $name : fail("unexpected block entry in $path");
	}
	return $names;
}

/**
 * @return array<string, array{min: int, max: int, default: int, properties: list<array{string, list<string>}>}>
 */
function readBlocks(string $path) : array{
	$blocks = [];
	foreach(readJson($path) as $block){
		if(!is_array($block) || !is_string($block["name"] ?? null) || !is_int($block["minStateId"] ?? null) || !is_int($block["maxStateId"] ?? null) || !is_int($block["defaultState"] ?? null) || !is_array($block["states"] ?? null)){
			fail("unexpected block entry in $path");
		}
		$properties = [];
		foreach($block["states"] as $state){
			$values = propertyValues($state); //checks that $state is an array with a string name
			$properties[] = [is_array($state) && is_string($state["name"]) ? $state["name"] : fail("bad property"), $values];
		}
		$blocks[$block["name"]] = ["min" => $block["minStateId"], "max" => $block["maxStateId"], "default" => $block["defaultState"], "properties" => $properties];
	}
	return $blocks;
}

/**
 * State id offset of a block state, given its property value indices (Java order: last property fastest).
 *
 * @param list<array{string, list<string>}> $properties
 * @param array<string, string>             $values
 */
function stateOffset(array $properties, array $values) : int{
	$offset = 0;
	foreach($properties as [$name, $possible]){
		$index = array_search($values[$name] ?? "", $possible, true);
		if($index === false){
			fail("value " . ($values[$name] ?? "(none)") . " of $name is not one of " . implode(",", $possible));
		}
		$offset = $offset * count($possible) + $index;
	}
	return $offset;
}

$argv ??= [];
if(count($argv) !== 2){
	fail("usage: php build/fenix-java-mappings.php <sources directory>");
}
$sources = $argv[1];
$geyserBlocksPath = "$sources/geyser/blocks.nbt";
$geyserBiomesPath = "$sources/geyser/biomes.json";
$protocolVersionsPath = "$sources/mcdata/protocolVersions.json";

//data versions
$dataVersions = [];
foreach(readJson($protocolVersionsPath) as $entry){
	if(is_array($entry) && is_string($entry["minecraftVersion"] ?? null) && is_int($entry["dataVersion"] ?? null)){
		$dataVersions[$entry["minecraftVersion"]] = $entry["dataVersion"];
	}
}
foreach([...VERSIONS, LAST_PATCH_RELEASE] as $version){
	if(!isset($dataVersions[$version])){
		fail("protocolVersions.json has no data version for $version");
	}
}

//Geyser's states, indexed by Java state id
$geyserRaw = gzdecode(Filesystem::fileGetContents($geyserBlocksPath));
if($geyserRaw === false){
	fail("$geyserBlocksPath is not gzip data");
}
$geyser = (new BigEndianNbtSerializer())->read($geyserRaw)->mustGetCompoundTag()->getListTag("bedrock_mappings", CompoundTag::class);
if($geyser === null){
	fail("$geyserBlocksPath has no bedrock_mappings list");
}
$geyserStates = $geyser->getValue();

$blocks = readBlocks("$sources/mcdata/" . JAVA_VERSION . "/blocks.json");
$totalStates = 0;
foreach(Utils::stringifyKeys($blocks) as $name => $block){
	$count = 1;
	foreach($block["properties"] as [, $values]){
		$count *= count($values);
	}
	if($block["max"] - $block["min"] + 1 !== $count){
		fail("$name: minecraft-data says " . ($block["max"] - $block["min"] + 1) . " states, its properties give $count");
	}
	$totalStates += $count;
}
if($totalStates !== count($geyserStates)){
	fail("minecraft-data " . JAVA_VERSION . " has $totalStates block states, Geyser's blocks.nbt " . count($geyserStates) . ": not the same Java version");
}

//translate every Java state; Bedrock states are deduplicated
$deserializer = GlobalBlockStateHandlers::getDeserializer();
$upgrader = GlobalBlockStateHandlers::getUpgrader()->getBlockStateUpgrader();
$bedrockStates = [];
$bedrockIndex = [];
$unsupported = [];
$blocksTag = CompoundTag::create();
ksort($blocks);
foreach(Utils::stringifyKeys($blocks) as $name => $block){
	$indices = [];
	for($stateId = $block["min"]; $stateId <= $block["max"]; ++$stateId){
		$entry = $geyserStates[$stateId];
		$identifier = $entry->getTag("bedrock_identifier");
		$bedrockName = "minecraft:" . ($identifier instanceof StringTag ? $identifier->getValue() : $name);
		$statesTag = $entry->getCompoundTag("state") ?? CompoundTag::create();
		$data = $upgrader->upgrade(new BlockStateData($bedrockName, $statesTag->getValue(), GEYSER_BEDROCK_VERSION));
		try{
			$deserializer->deserialize($data);
		}catch(BlockStateDeserializeException $e){
			$unsupported[$name] = $data->getName() . ": " . $e->getMessage();
			$data = BlockStateData::current("minecraft:air", []);
		}
		$key = (new BigEndianNbtSerializer())->write(new TreeRoot($data->toVanillaNbt()));
		if(!isset($bedrockIndex[$key])){
			$bedrockIndex[$key] = count($bedrockStates);
			$bedrockStates[] = $data->toVanillaNbt();
		}
		$indices[] = $bedrockIndex[$key];
	}
	$properties = new ListTag();
	foreach($block["properties"] as [$propertyName, $values]){
		$properties->push(CompoundTag::create()
			->setString("name", $propertyName)
			->setTag("values", new ListTag(array_map(fn(string $v) => new StringTag($v), $values))));
	}
	$blockTag = CompoundTag::create()
		->setTag("properties", $properties)
		->setInt("default", $block["default"] - $block["min"])
		->setTag("states", new IntArrayTag($indices));
	if(in_array($name, ALWAYS_IN_WATER, true)){
		$blockTag->setByte("in_water", 1);
	}
	$blocksTag->setTag($name, $blockTag);
}

//states with a known meaning, to catch a wrong state order or misaligned data
$checks = [
	["water", ["level" => "0"], "minecraft:water"],
	["oak_log", ["axis" => "z"], "minecraft:oak_log"],
	["red_bed", ["facing" => "north", "occupied" => "false", "part" => "foot"], "minecraft:bed"],
	["redstone_wire", ["east" => "none", "north" => "none", "power" => "7", "south" => "none", "west" => "none"], "minecraft:redstone_wire"],
	["oak_stairs", ["facing" => "east", "half" => "top", "shape" => "straight", "waterlogged" => "false"], "minecraft:oak_stairs"],
];
foreach($checks as [$javaName, $values, $expectedName]){
	$block = $blocks[$javaName] ?? fail("check block $javaName is missing");
	$index = $blocksTag->getCompoundTag($javaName)?->getIntArray("states")[stateOffset($block["properties"], $values)] ?? fail("no state");
	$state = $bedrockStates[$index];
	if($state->getString("name") !== $expectedName){
		fail("$javaName " . json_encode($values) . " maps to " . $state->getString("name") . ", expected $expectedName");
	}
}
$check = fn(string $javaName, array $values, string $tag) => $bedrockStates[$blocksTag->getCompoundTag($javaName)?->getIntArray("states")[stateOffset($blocks[$javaName]["properties"], $values)] ?? 0]->getCompoundTag("states")?->getTag($tag)?->getValue();
if($check("redstone_wire", ["east" => "none", "north" => "none", "power" => "7", "south" => "none", "west" => "none"], "redstone_signal") !== 7){
	fail("redstone_wire power 7 does not map to redstone_signal 7: the state order is wrong");
}
if($check("oak_log", ["axis" => "z"], "pillar_axis") !== "z"){
	fail("oak_log axis=z does not map to pillar_axis z");
}
if($check("red_bed", ["facing" => "north", "occupied" => "false", "part" => "foot"], "head_piece_bit") !== 0){
	fail("red_bed part=foot does not map to head_piece_bit 0");
}

//renames: every block that disappears between two versions must be explained
$renamesTag = CompoundTag::create();
$previous = null;
foreach(VERSIONS as $version){
	//older versions only matter for their block names (their int properties are not always listed with values)
	$names = readBlockNames("$sources/mcdata/$version/blocks.json");
	if($previous !== null){
		foreach(array_diff($previous, $names) as $removed){
			if(isset(RENAMES[$removed])){
				if(!isset($blocks[RENAMES[$removed]])){
					fail("rename target " . RENAMES[$removed] . " of $removed is not a " . JAVA_VERSION . " block");
				}
				$renamesTag->setTag($removed, CompoundTag::create()->setString("name", RENAMES[$removed])->setInt("before_data_version", $dataVersions[$version]));
			}elseif(!in_array($removed, removedBlocks(), true)){
				fail("block $removed disappeared in $version: add it to RENAMES or removedBlocks()");
			}
		}
	}
	$previous = $names;
}
foreach(RENAMES as $old => $new){
	if(!$renamesTag->getTag($old) instanceof CompoundTag){
		fail("RENAMES has $old, which no version removed");
	}
}
$propertyRenamesTag = CompoundTag::create();
foreach(PROPERTY_RENAMES as $block => [$since, $properties]){
	if(!isset($dataVersions[$since])){
		fail("PROPERTY_RENAMES uses $since, which has no data version");
	}
	$blockTag = CompoundTag::create();
	foreach($properties as $property => $values){
		$valuesTag = CompoundTag::create();
		foreach($values as $old => [$newProperty, $newValue]){
			$valuesTag->setTag($old, CompoundTag::create()->setString("property", $newProperty)->setString("value", $newValue));
		}
		$blockTag->setTag($property, $valuesTag);
	}
	$propertyRenamesTag->setTag($block, CompoundTag::create()->setInt("before_data_version", $dataVersions[$since])->setTag("properties", $blockTag));
}

//biomes: Java name => Bedrock numeric id, which PocketMine must know
$biomesTag = CompoundTag::create();
$biomeMap = LegacyBiomeIdToStringIdMap::getInstance();
foreach(Utils::promoteKeys(readJson($geyserBiomesPath)) as $javaBiome => $entry){
	if(!is_string($javaBiome) || !str_starts_with($javaBiome, "minecraft:") || !is_array($entry) || !is_int($entry["bedrock_id"] ?? null)){
		fail("unexpected entry in biomes.json");
	}
	if($biomeMap->legacyToString($entry["bedrock_id"]) === null){
		fail("$javaBiome maps to Bedrock biome id " . $entry["bedrock_id"] . ", which PocketMine does not know");
	}
	$biomesTag->setInt(substr($javaBiome, 10), $entry["bedrock_id"]);
}

$root = CompoundTag::create()
	->setInt("format", FORMAT_VERSION)
	->setString("java_version", JAVA_VERSION)
	->setInt("min_data_version", $dataVersions[VERSIONS[0]])
	->setInt("max_data_version", $dataVersions[LAST_PATCH_RELEASE])
	->setInt("bedrock_version", BlockStateData::CURRENT_VERSION)
	->setTag("sources", CompoundTag::create()
		->setString("geyser_mappings", GEYSER_COMMIT)
		->setString("minecraft_data", MINECRAFT_DATA_COMMIT)
		->setString("geyser_blocks_sha256", (string) hash_file("sha256", $geyserBlocksPath))
		->setString("geyser_biomes_sha256", (string) hash_file("sha256", $geyserBiomesPath)))
	->setTag("bedrock_states", new ListTag($bedrockStates))
	->setTag("blocks", $blocksTag)
	->setTag("renames", $renamesTag)
	->setTag("property_renames", $propertyRenamesTag)
	->setTag("biomes", $biomesTag)
	->setTag("unsupported", new ListTag(array_map(fn(string $s) => new StringTag($s), array_keys($unsupported))));

$out = dirname(__DIR__) . "/resources/fenix-java/java-blocks.nbt";
$encoded = zlib_encode((new BigEndianNbtSerializer())->write(new TreeRoot($root)), ZLIB_ENCODING_GZIP, 9);
if($encoded === false){
	fail("could not compress the table");
}
Filesystem::safeFilePutContents($out, $encoded);
fwrite(STDERR, sprintf("Wrote %s: %d Java blocks, %d Java states, %d Bedrock states, %d renames, %d biomes, %d Java blocks not supported by PocketMine (air), %d bytes\n",
	$out, count($blocks), $totalStates, count($bedrockStates), count(RENAMES), $biomesTag->count(), count($unsupported), strlen($encoded)));
foreach(Utils::stringifyKeys($unsupported) as $name => $reason){
	fwrite(STDERR, "  not supported by PocketMine (air): $name ($reason)\n");
}
