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
 * Measures the Java world importer: writes a synthetic Java 26.1 world (terrain-like sections: stone, deepslate, ores,
 * dirt, grass, water, waterlogged and directional blocks, several biomes per section), converts it to LevelDB the way
 * WorldManager does, and prints the speed and peak memory.
 *
 * Usage (from the repository root): php tests/phpunit/fenix/world/java-import-benchmark.php [--regions=N]
 * Each region is 32x32 chunks (512x512 blocks). Needs ext-leveldb. The conversion runs in a separate PHP process, so
 * that its peak memory is not mixed up with the memory used to write the test world.
 */

namespace pocketmine\fenix\world\benchmark;

use pocketmine\fenix\world\JavaWorldBuilder;
use pocketmine\fenix\world\JavaWorldFormats;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\FormatConverter;
use pocketmine\world\format\io\WorldProviderManager;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function count;
use function dirname;
use function escapeshellarg;
use function getopt;
use function is_string;
use function memory_get_peak_usage;
use function microtime;
use function mkdir;
use function mt_rand;
use function mt_srand;
use function passthru;
use function printf;
use function random_bytes;
use function sys_get_temp_dir;
use const PHP_BINARY;
use const PHP_EOL;

require_once dirname(__DIR__, 4) . "/vendor/autoload.php";

$options = getopt("", ["regions:", "convert:"]);
if(isset($options["convert"]) && is_string($options["convert"])){
	$dir = $options["convert"];
	$start = microtime(true);
	$manager = new WorldProviderManager();
	$provider = JavaWorldFormats::open(Path::join($dir, "world"), new \PrefixedLogger(\GlobalLogger::get(), "benchmark"), true);
	$chunkCount = $provider->calculateChunkCount();
	(new FormatConverter($provider, $manager->getDefault(), Path::join($dir, "backups"), new \PrefixedLogger(\GlobalLogger::get(), "benchmark"), 1024))->execute();
	$seconds = microtime(true) - $start;
	printf("Converted %d chunks in %.1f s (%.0f chunks/s); peak memory of the conversion process %.0f MiB%s",
		$chunkCount, $seconds, $chunkCount / $seconds, memory_get_peak_usage() / 1048576, PHP_EOL);
	exit(0);
}
$regions = isset($options["regions"]) && is_string($options["regions"]) ? (int) $options["regions"] : 1;

mt_srand(26_1);
$stone = [
	["minecraft:stone", []], ["minecraft:deepslate", ["axis" => "y"]], ["minecraft:andesite", []], ["minecraft:granite", []],
	["minecraft:diorite", []], ["minecraft:gravel", []], ["minecraft:dirt", []], ["minecraft:coal_ore", []], ["minecraft:iron_ore", []],
	["minecraft:copper_ore", []], ["minecraft:deepslate_iron_ore", []], ["minecraft:tuff", []], ["minecraft:cave_air", []],
	["minecraft:water", ["level" => "0"]], ["minecraft:lava", ["level" => "0"]], ["minecraft:glow_lichen", ["down" => "false", "east" => "true", "north" => "false", "south" => "false", "up" => "false", "waterlogged" => "false", "west" => "false"]],
];
$surface = [
	["minecraft:air", []], ["minecraft:grass_block", ["snowy" => "false"]], ["minecraft:dirt", []], ["minecraft:short_grass", []],
	["minecraft:oak_log", ["axis" => "y"]], ["minecraft:oak_leaves", ["distance" => "1", "persistent" => "false", "waterlogged" => "false"]],
	["minecraft:water", ["level" => "0"]], ["minecraft:sand", []], ["minecraft:poppy", []], ["minecraft:dandelion", []],
	["minecraft:oak_stairs", ["facing" => "north", "half" => "bottom", "shape" => "straight", "waterlogged" => "true"]],
	["minecraft:seagrass", []], ["minecraft:kelp_plant", []], ["minecraft:birch_log", ["axis" => "y"]],
];
$biomes = ["minecraft:plains", "minecraft:forest", "minecraft:river", "minecraft:dripstone_caves", "minecraft:lush_caves", "minecraft:birch_forest"];

$section = function(int $y, array $palette) use ($biomes) : \pocketmine\nbt\tag\CompoundTag{
	$blocks = [];
	for($i = 0; $i < 4096; ++$i){
		//mostly the first entries, like real terrain
		$r = mt_rand(0, 99);
		$blocks[$i] = $r < 70 ? 0 : ($r < 85 ? 1 : mt_rand(2, count($palette) - 1));
	}
	$cells = [];
	for($c = 0; $c < 64; ++$c){
		$cells[$c] = mt_rand(0, 2);
	}
	return JavaWorldBuilder::section($y, $palette, $blocks, [$biomes[mt_rand(0, 5)], $biomes[mt_rand(0, 5)], $biomes[mt_rand(0, 5)]], $cells);
};

$dir = Path::join(sys_get_temp_dir(), "fenix-java-benchmark-" . bin2hex(random_bytes(4)));
$world = Path::join($dir, "world");
mkdir($dir);
$start = microtime(true);
$chunkCount = 0;
for($region = 0; $region < $regions; ++$region){
	$chunks = [];
	for($x = 0; $x < 32; ++$x){
		for($z = 0; $z < 32; ++$z){
			$sections = [];
			for($y = -4; $y <= 3; ++$y){
				$sections[] = $section($y, $stone); //underground: dense, many states
			}
			$sections[] = $section(4, $surface); //surface
			for($y = 5; $y <= 19; ++$y){
				$sections[] = JavaWorldBuilder::section($y, [["minecraft:air", []]]); //sky
			}
			$chunks[] = JavaWorldBuilder::chunk(($region << 5) | $x, $z, $sections);
			++$chunkCount;
		}
	}
	JavaWorldBuilder::writeWorld($world, $chunks);
}
printf("Wrote %d chunks (%d regions) in %.1f s%s", $chunkCount, $regions, microtime(true) - $start, PHP_EOL);

passthru(escapeshellarg(PHP_BINARY) . " -d memory_limit=1G " . escapeshellarg(__FILE__) . " --convert=" . escapeshellarg($dir));
Filesystem::recursiveUnlink($dir);
