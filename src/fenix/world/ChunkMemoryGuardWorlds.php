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

/**
 * What ChunkMemoryGuard needs from the loaded worlds. The server uses ChunkMemoryGuardWorldManager; tests use a fake,
 * because a real World cannot be built without a running Server.
 */
interface ChunkMemoryGuardWorlds{
	/**
	 * Every loaded world (also those with nothing to unload, so the guard can forget worlds that were unloaded) with the
	 * loaded chunks the guard may unload (see ChunkMemoryGuard::mayUnload()), in the order they were loaded.
	 *
	 * @param int[][] $skip world id => chunk hash => anything: chunks not to look at (a plugin refused their unload)
	 * @phpstan-param array<int, array<int, int>> $skip
	 *
	 * @return int[][] world id => chunk hashes
	 * @phpstan-return array<int, list<int>>
	 */
	public function findUnloadable(array $skip) : array;

	/**
	 * Unloads one chunk if it is still loaded and may still be unloaded, saving it and firing ChunkUnloadEvent like
	 * upstream's own unloads.
	 *
	 * @return int ChunkMemoryGuard::RESULT_UNLOADED, RESULT_REFUSED (a plugin cancelled the event) or RESULT_SKIPPED
	 */
	public function unload(int $worldId, int $chunkHash) : int;

	/**
	 * Lets every world go on with the requests for new terrain that are waiting, as far as
	 * ChunkMemoryGuard::populationLimit() allows.
	 */
	public function continuePopulation() : void;
}
