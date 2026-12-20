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

use pocketmine\math\Vector3;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\utils\Filesystem;
use pocketmine\utils\TextFormat;
use pocketmine\world\format\io\data\JavaWorldData;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use function basename;
use function clearstatcache;
use function dirname;
use function filesize;
use function in_array;
use function is_file;
use function mb_scrub;
use function mb_substr;
use function preg_replace;
use function str_starts_with;
use function trim;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;

/**
 * PocketMine-Fenix (experimental): level.dat of a Java Edition 1.18+ world. Seed and spawn moved into
 * WorldGenSettings; the file is read with JavaNbtReader, which accepts TAG_Long_Array.
 */
final class ModernJavaWorldData extends JavaWorldData{
	private const MAX_LEVEL_DAT_SIZE = 4 * 1024 * 1024;
	public const MAX_NAME_LENGTH = 64;

	/**
	 * The imported world is only read: its level.dat is never written. The converted world gets its own world data.
	 */
	public function save() : void{
		//NOOP
	}

	/**
	 * @throws CorruptedWorldException
	 */
	public static function readDataTag(string $levelDatPath) : CompoundTag{
		clearstatcache(true, $levelDatPath);
		$size = is_file($levelDatPath) ? @filesize($levelDatPath) : false;
		if($size === false){
			throw new CorruptedWorldException("Cannot read " . $levelDatPath);
		}
		if($size > self::MAX_LEVEL_DAT_SIZE){
			throw new CorruptedWorldException("level.dat is larger than " . self::MAX_LEVEL_DAT_SIZE . " bytes");
		}
		try{
			$raw = Filesystem::fileGetContents($levelDatPath);
			$decompressed = JavaRegionReader::inflate($raw, str_starts_with($raw, "\x1f\x8b") ? ZLIB_ENCODING_GZIP : ZLIB_ENCODING_DEFLATE, self::MAX_LEVEL_DAT_SIZE * 4);
			$data = JavaNbtReader::read($decompressed, ["Data"])->mustGetCompoundTag()->getTag("Data");
		}catch(\RuntimeException | CorruptedChunkException $e){
			//NbtException is a RuntimeException too
			throw new CorruptedWorldException("Failed to read level.dat: " . $e->getMessage(), 0, $e);
		}
		if(!$data instanceof CompoundTag){
			throw new CorruptedWorldException("Missing 'Data' key or wrong type in level.dat");
		}
		return $data;
	}

	/**
	 * The Java data version of the world (0 for very old worlds that do not record it).
	 *
	 * @throws CorruptedWorldException
	 */
	public static function readDataVersion(string $levelDatPath) : int{
		$version = self::readDataTag($levelDatPath)->getTag("DataVersion");
		return $version instanceof IntTag ? $version->getValue() : 0;
	}

	/**
	 * Tags read later by the world data getters and the converter, with the types they may have. The generator tags
	 * are left out: upstream's fix() replaces them when their type is wrong.
	 */
	private const TAG_TYPES = [
		"LevelName" => [StringTag::class],
		"RandomSeed" => [LongTag::class],
		"SpawnX" => [IntTag::class],
		"SpawnY" => [IntTag::class],
		"SpawnZ" => [IntTag::class],
		"Time" => [LongTag::class, IntTag::class], //BaseNbtWorldData::getTime() reads both
		"DayTime" => [LongTag::class],
		"Difficulty" => [ByteTag::class],
		"rainTime" => [IntTag::class],
		"thunderTime" => [IntTag::class],
		"raining" => [ByteTag::class],
		"thundering" => [ByteTag::class],
		"WorldGenSettings" => [CompoundTag::class],
		"GameRules" => [CompoundTag::class],
	];

	protected function load() : CompoundTag{
		$data = self::readDataTag($this->dataPath);
		foreach(self::TAG_TYPES as $name => $classes){
			$tag = $data->getTag($name);
			if($tag !== null && !in_array($tag::class, $classes, true)){
				throw new CorruptedWorldException("level.dat: '$name' has the wrong type (" . $tag::class . ")");
			}
		}
		$seed = $data->getCompoundTag("WorldGenSettings")?->getTag("seed");
		if($seed !== null && !$seed instanceof LongTag){
			throw new CorruptedWorldException("level.dat: 'WorldGenSettings.seed' has the wrong type (" . $seed::class . ")");
		}
		//the name becomes the converted world's display name and appears in log prefixes: it must exist and be clean
		$name = $data->getTag("LevelName");
		$data->setString("LevelName", self::cleanName($name instanceof StringTag ? $name->getValue() : "", basename(dirname($this->dataPath))));
		return $data;
	}

	/**
	 * A world name that is safe to show and log: no formatting codes or control characters, at most MAX_NAME_LENGTH
	 * characters, and the folder name when nothing is left.
	 */
	public static function cleanName(string $name, string $fallback) : string{
		foreach([$name, $fallback, "Imported world"] as $candidate){
			$clean = trim((string) preg_replace('/[\x00-\x1f\x7f]/u', "", TextFormat::clean(mb_scrub($candidate, "UTF-8"))));
			if($clean !== ""){
				return mb_substr($clean, 0, self::MAX_NAME_LENGTH, "UTF-8");
			}
		}
		return "Imported world";
	}

	public function getSeed() : int{
		$seed = $this->compoundTag->getCompoundTag("WorldGenSettings")?->getTag("seed");
		return $seed instanceof LongTag ? $seed->getValue() : $this->compoundTag->getLong("RandomSeed", 0);
	}

	public function getSpawn() : Vector3{
		return new Vector3(
			$this->compoundTag->getInt("SpawnX", 0),
			$this->compoundTag->getInt("SpawnY", 64),
			$this->compoundTag->getInt("SpawnZ", 0)
		);
	}
}
