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

namespace pocketmine\fenix\world;

use pocketmine\math\Vector3;
use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\data\JavaWorldData;
use pocketmine\world\format\io\exception\CorruptedWorldException;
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

	protected function load() : CompoundTag{
		return self::readDataTag($this->dataPath);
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
