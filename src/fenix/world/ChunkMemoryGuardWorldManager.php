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

use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use pocketmine\world\WorldManager;
use function abs;

/**
 * ChunkMemoryGuardWorlds over the server's real worlds, through the public World API only. Keeps no reference to a
 * World: worlds are looked up by id every time, so a world that was unloaded is simply skipped.
 */
final class ChunkMemoryGuardWorldManager implements ChunkMemoryGuardWorlds{
	public function __construct(
		private WorldManager $worldManager
	){}

	public function findUnloadable(array $skip) : array{
		$result = [];
		foreach($this->worldManager->getWorlds() as $world){
			$worldId = $world->getId();
			$unused = [];
			// same as World::isSpawnChunk(), computed once per world instead of once per chunk
			$spawn = $world->getSpawnLocation();
			$spawnX = ((int) $spawn->x) >> Chunk::COORD_BIT_SIZE;
			$spawnZ = ((int) $spawn->z) >> Chunk::COORD_BIT_SIZE;
			foreach($world->getLoadedChunks() as $hash => $_){
				if(isset($skip[$worldId][$hash])){
					continue;
				}
				World::getXZ($hash, $x, $z);
				if(self::isUnloadable($world, $x, $z, abs($x - $spawnX) <= 1 && abs($z - $spawnZ) <= 1)){
					$unused[] = $hash;
				}
			}
			$result[$worldId] = $unused;
		}
		return $result;
	}

	public function unload(int $worldId, int $chunkHash) : int{
		$world = $this->worldManager->getWorld($worldId);
		if($world === null || !$world->isLoaded()){
			return ChunkMemoryGuard::RESULT_SKIPPED;
		}
		World::getXZ($chunkHash, $x, $z);
		if(!$world->isChunkLoaded($x, $z) || !self::isUnloadable($world, $x, $z)){
			return ChunkMemoryGuard::RESULT_SKIPPED;
		}
		// unloadChunk() saves the chunk (when autosave is on) and fires ChunkUnloadEvent, like upstream's unloads
		return $world->unloadChunk($x, $z, true) ? ChunkMemoryGuard::RESULT_UNLOADED : ChunkMemoryGuard::RESULT_REFUSED;
	}

	public function continuePopulation() : void{
		foreach($this->worldManager->getWorlds() as $world){
			if($world->isLoaded()){ // what a request was waiting for may have unloaded it, in the world before
				$world->drainPopulationRequestQueue();
			}
		}
	}

	private static function isUnloadable(World $world, int $x, int $z, ?bool $spawnChunk = null) : bool{
		return ChunkMemoryGuard::mayUnload(
			$world->isChunkInUse($x, $z),
			$spawnChunk ?? $world->isSpawnChunk($x, $z),
			$world->isChunkLocked($x, $z),
			$world->getAutoSave(),
			$world->getChunk($x, $z)?->isTerrainDirty()
		);
	}
}
