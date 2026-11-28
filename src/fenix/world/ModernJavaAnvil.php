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

use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\region\RegionWorldProvider;
use pocketmine\world\format\io\WorldData;
use Symfony\Component\Filesystem\Path;

/**
 * PocketMine-Fenix (experimental): read-only provider for Java Edition 1.18+ worlds. Like upstream's Anvil provider
 * it is only used to convert the world to the default format when it is loaded.
 */
final class ModernJavaAnvil extends RegionWorldProvider{
	private ?ModernJavaChunkReader $reader = null;

	protected static function getRegionFileExtension() : string{
		return "mca";
	}

	protected static function getPcWorldFormatVersion() : int{
		return 19133;
	}

	protected function loadLevelData() : WorldData{
		return new ModernJavaWorldData(Path::join($this->getPath(), "level.dat"));
	}

	protected function deserializeChunk(string $data, \Logger $logger) : LoadedChunkData{
		return ($this->reader ??= new ModernJavaChunkReader(new JavaBlockStateTranslator()))->read($data);
	}

	public function getWorldMinY() : int{
		return -64;
	}

	public function getWorldMaxY() : int{
		return 320;
	}
}
