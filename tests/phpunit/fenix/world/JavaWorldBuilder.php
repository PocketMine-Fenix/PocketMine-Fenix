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

use pocketmine\nbt\tag\ByteArrayTag;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\IntArrayTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\Tag;
use pocketmine\utils\Utils;
use function array_fill;
use function array_map;
use function array_values;
use function chr;
use function count;
use function file_put_contents;
use function intdiv;
use function is_dir;
use function mkdir;
use function pack;
use function str_repeat;
use function strlen;
use function substr_replace;
use function zlib_encode;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;

/**
 * Writes Java Edition 1.18+ worlds for the importer tests, the way Java does: big-endian NBT with TAG_Long_Array,
 * paletted sections with Java's index packing, region files with a location table. Nothing comes from a real world.
 */
final class JavaWorldBuilder{
	public const DATA_VERSION_26_1 = 4786;

	private function __construct(){
		//NOOP
	}

	public static function javaIndex(int $x, int $y, int $z) : int{
		return ($y << 8) | ($z << 4) | $x;
	}

	/**
	 * Java 1.16+ packing: $bits per entry, floor(64 / $bits) entries per long, least significant first.
	 *
	 * @param int[] $indices
	 * @phpstan-param list<int> $indices
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function packJava(array $indices, int $bits) : array{
		$perLong = intdiv(64, $bits);
		$longs = [];
		for($i = 0; $i < count($indices); $i += $perLong){
			$long = 0;
			for($j = 0; $j < $perLong && $i + $j < count($indices); ++$j){
				$long |= $indices[$i + $j] << ($j * $bits);
			}
			$longs[] = $long;
		}
		return $longs;
	}

	/**
	 * @param int[] $longs
	 * @phpstan-param list<int> $longs
	 */
	public static function longArray(array $longs) : ListTag{
		$tags = [];
		foreach($longs as $long){
			$tags[] = new LongTag($long);
		}
		return new ListTag($tags, \pocketmine\nbt\NBT::TAG_Long);
	}

	/**
	 * A section. $blocks maps Java indices (javaIndex()) to palette indices; every other block is palette entry 0.
	 *
	 * @param array{string, array<string, string>}[] $palette      Java block name and properties
	 * @param array<int, int>                        $blocks
	 * @param string[]                               $biomePalette
	 * @param array<int, int>                        $biomeCells   cell index ((y << 4) | (z << 2) | x, 4x4x4 cells) => biome palette index
	 */
	public static function section(int $y, array $palette, array $blocks = [], array $biomePalette = ["minecraft:plains"], array $biomeCells = []) : CompoundTag{
		$paletteTags = [];
		foreach($palette as [$name, $properties]){
			$entry = CompoundTag::create()->setString("Name", $name);
			if(count($properties) > 0){
				$propertiesTag = CompoundTag::create();
				foreach(Utils::stringifyKeys($properties) as $property => $value){
					$propertiesTag->setString($property, $value);
				}
				$entry->setTag("Properties", $propertiesTag);
			}
			$paletteTags[] = $entry;
		}
		$blockStates = CompoundTag::create()->setTag("palette", new ListTag($paletteTags));
		if(count($palette) > 1){
			$indices = array_fill(0, 4096, 0);
			foreach($blocks as $index => $paletteIndex){
				$indices[$index] = $paletteIndex;
			}
			$bits = 4;
			while((1 << $bits) < count($palette)){
				++$bits;
			}
			$blockStates->setTag("data", self::longArray(self::packJava(array_values($indices), $bits)));
		}

		$biomes = CompoundTag::create()->setTag("palette", new ListTag(array_map(fn(string $b) => new StringTag($b), $biomePalette)));
		if(count($biomePalette) > 1){
			$cells = array_fill(0, 64, 0);
			foreach($biomeCells as $cell => $paletteIndex){
				$cells[$cell] = $paletteIndex;
			}
			$bits = 1;
			while((1 << $bits) < count($biomePalette)){
				++$bits;
			}
			$biomes->setTag("data", self::longArray(self::packJava(array_values($cells), $bits)));
		}

		return CompoundTag::create()
			->setByte("Y", $y)
			->setTag("block_states", $blockStates)
			->setTag("biomes", $biomes);
	}

	/**
	 * @param CompoundTag[] $sections
	 */
	public static function chunk(int $chunkX, int $chunkZ, array $sections, int $dataVersion = self::DATA_VERSION_26_1, string $status = "minecraft:full") : CompoundTag{
		return CompoundTag::create()
			->setInt("DataVersion", $dataVersion)
			->setInt("xPos", $chunkX)
			->setInt("zPos", $chunkZ)
			->setInt("yPos", -4)
			->setString("Status", $status)
			->setTag("sections", new ListTag($sections))
			//Java writes much more; the importer must skip what it does not use
			->setTag("block_entities", new ListTag([CompoundTag::create()->setString("id", "minecraft:chest")->setInt("x", $chunkX << 4)->setInt("y", 64)->setInt("z", $chunkZ << 4)]))
			->setTag("Heightmaps", CompoundTag::create()->setTag("WORLD_SURFACE", self::longArray(array_fill(0, 37, 0))))
			->setByte("isLightOn", 1);
	}

	/**
	 * Java NBT: like pocketmine/nbt's big-endian format, but every list of longs is written as TAG_Long_Array (12),
	 * which is how Java stores palette data and heightmaps.
	 */
	public static function encode(CompoundTag $root, string $name = "") : string{
		return chr(10) . pack("n", strlen($name)) . $name . self::payload($root);
	}

	private static function payload(Tag $tag) : string{
		return match(true){
			$tag instanceof ByteTag => pack("c", $tag->getValue()),
			$tag instanceof ShortTag => pack("n", $tag->getValue() & 0xffff),
			$tag instanceof IntTag => pack("N", $tag->getValue() & 0xffffffff),
			$tag instanceof LongTag => pack("J", $tag->getValue()),
			$tag instanceof FloatTag => pack("G", $tag->getValue()),
			$tag instanceof DoubleTag => pack("E", $tag->getValue()),
			$tag instanceof StringTag => pack("n", strlen($tag->getValue())) . $tag->getValue(),
			$tag instanceof ByteArrayTag => pack("N", strlen($tag->getValue())) . $tag->getValue(),
			$tag instanceof IntArrayTag => pack("N", count($tag->getValue())) . pack("N*", ...$tag->getValue()),
			$tag instanceof ListTag => self::listPayload($tag),
			$tag instanceof CompoundTag => self::compoundPayload($tag),
			default => throw new \InvalidArgumentException("Unsupported tag " . $tag::class)
		};
	}

	private static function listPayload(ListTag $list) : string{
		if($list->getTagType() === \pocketmine\nbt\NBT::TAG_Long){
			$out = pack("N", $list->count());
			foreach($list as $long){
				$out .= self::payload($long);
			}
			return $out; //caller wrote type 12
		}
		$out = pack("C", $list->count() > 0 ? $list->getTagType() : 0) . pack("N", $list->count());
		foreach($list as $element){
			$out .= self::payload($element);
		}
		return $out;
	}

	private static function compoundPayload(CompoundTag $compound) : string{
		$out = "";
		foreach($compound as $name => $child){
			$type = $child instanceof ListTag && $child->getTagType() === \pocketmine\nbt\NBT::TAG_Long ? 12 : $child->getType();
			$out .= pack("C", $type) . pack("n", strlen($name)) . $name . self::payload($child);
		}
		return $out . chr(0);
	}

	/**
	 * Region file contents. $chunks: local index (z << 5 | x) => chunk payload (see chunkPayload()).
	 *
	 * @param array<int, string> $chunks
	 */
	public static function region(array $chunks) : string{
		$locations = str_repeat("\0", 4096);
		$body = "";
		$sector = 2;
		foreach($chunks as $index => $payload){
			$padded = $payload . str_repeat("\0", (4096 - strlen($payload) % 4096) % 4096);
			$sectors = intdiv(strlen($padded), 4096);
			$entry = chr(($sector >> 16) & 0xff) . chr(($sector >> 8) & 0xff) . chr($sector & 0xff) . pack("C", $sectors);
			$locations = substr_replace($locations, $entry, $index * 4, 4);
			$body .= $padded;
			$sector += $sectors;
		}
		return $locations . str_repeat("\0", 4096) . $body; //location table, timestamps, chunks
	}

	/**
	 * Length, compression type and data of one chunk inside a region file.
	 */
	public static function chunkPayload(string $nbt, int $compression = 2) : string{
		$data = match($compression){
			1 => zlib_encode($nbt, ZLIB_ENCODING_GZIP),
			2 => zlib_encode($nbt, ZLIB_ENCODING_DEFLATE),
			default => $nbt
		};
		if($data === false){
			throw new \RuntimeException("Compression failed");
		}
		return pack("N", strlen($data) + 1) . pack("C", $compression) . $data;
	}

	/**
	 * A whole world: level.dat and region files for the given chunks.
	 *
	 * @param CompoundTag[] $chunks
	 */
	public static function writeWorld(string $directory, array $chunks, int $dataVersion = self::DATA_VERSION_26_1) : void{
		if(!is_dir($directory . "/region")){
			mkdir($directory . "/region", 0777, true);
		}
		$data = CompoundTag::create()
			->setInt("DataVersion", $dataVersion)
			->setString("LevelName", "Imported")
			->setInt("SpawnX", 0)->setInt("SpawnY", 64)->setInt("SpawnZ", 0)
			->setLong("Time", 1000)
			->setTag("WorldGenSettings", CompoundTag::create()->setLong("seed", 1234));
		$levelDat = zlib_encode(self::encode(CompoundTag::create()->setTag("Data", $data)), ZLIB_ENCODING_GZIP);
		file_put_contents($directory . "/level.dat", $levelDat === false ? "" : $levelDat);

		$regions = [];
		foreach($chunks as $chunk){
			$x = $chunk->getInt("xPos");
			$z = $chunk->getInt("zPos");
			$regions[($x >> 5) . "." . ($z >> 5)][(($z & 31) << 5) | ($x & 31)] = self::chunkPayload(self::encode($chunk));
		}
		foreach(Utils::stringifyKeys($regions) as $name => $regionChunks){
			file_put_contents($directory . "/region/r.$name.mca", self::region($regionChunks));
		}
	}
}
