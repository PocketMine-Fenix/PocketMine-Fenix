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
use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\data\JavaWorldData;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use function in_array;
use function zlib_decode;

/**
 * PocketMine-Fenix (experimental): level.dat of a Java Edition 1.18+ world. Seed and spawn moved into
 * WorldGenSettings; the file is read with JavaNbtReader, which accepts TAG_Long_Array.
 */
final class ModernJavaWorldData extends JavaWorldData{

	/**
	 * @throws CorruptedWorldException
	 */
	public static function readDataTag(string $levelDatPath) : CompoundTag{
		try{
			$raw = Filesystem::fileGetContents($levelDatPath);
		}catch(\RuntimeException $e){
			throw new CorruptedWorldException($e->getMessage(), 0, $e);
		}
		$decompressed = @zlib_decode($raw);
		if($decompressed === false){
			throw new CorruptedWorldException("Failed to decompress level.dat contents");
		}
		try{
			$data = JavaNbtReader::read($decompressed)->mustGetCompoundTag()->getTag("Data");
		}catch(NbtException $e){
			throw new CorruptedWorldException($e->getMessage(), 0, $e);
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
		return $data;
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
