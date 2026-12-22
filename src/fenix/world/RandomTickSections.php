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
use pocketmine\world\format\SubChunk;
use function array_keys;
use function hrtime;
use function spl_object_id;

/**
 * World::tickChunk() picks random blocks in every non-empty subchunk of every ticking chunk, 20 times per second, also
 * where nothing can react (most subchunks are plain stone). This leaves those out.
 *
 * A subchunk is kept when its palette has a block that ticks randomly, so it may be kept without need (the palette can
 * list blocks that are gone). The answer is remembered until a block of the chunk or the world's list of random-tick
 * blocks changes, and for at most MAX_AGE_NS. Changes the chunk does not report here (written straight into a SubChunk,
 * even if the plugin then sets DIRTY_FLAG_BLOCKS, or saved before the next tick) are only noticed when it expires, so a
 * new random-tick block may wait up to 1 second for its first chance to tick.
 *
 * Can be deleted when upstream itself skips subchunks without random-tick blocks.
 */
final class RandomTickSections{
	/**
	 * Extra flag next to Chunk::DIRTY_FLAG_BLOCKS, set by Chunk::setBlockStateId(), setSubChunk() and setTerrainDirty()
	 * and cleared here (the upstream flag stays set until the chunk is saved, minutes later). A high bit, so that it
	 * does not meet a new upstream flag.
	 */
	public const BLOCKS_CHANGED = 1 << 30;

	private const MAX_AGE_NS = 1_000_000_000;

	/**
	 * chunk => [when it expires, the list of random-tick blocks it was made with, subchunk indexes]
	 * @phpstan-var \WeakMap<Chunk, array{int, array<int, true>, list<int>}>|null
	 */
	private static ?\WeakMap $cache = null;

	private function __construct(){
		//NOOP
	}

	/**
	 * @param true[] $randomTickBlocks state ID => true
	 * @phpstan-param array<int, true> $randomTickBlocks
	 *
	 * @return SubChunk[] subchunk index => subchunk
	 * @phpstan-return array<int, SubChunk>
	 */
	public static function get(Chunk $chunk, array $randomTickBlocks) : array{
		$cache = self::$cache ??= new \WeakMap();
		if($chunk->getTerrainDirtyFlag(self::BLOCKS_CHANGED)){
			$chunk->setTerrainDirtyFlag(self::BLOCKS_CHANGED, false);
			unset($cache[$chunk]);
		}

		$now = (int) hrtime(true);
		$entry = $cache[$chunk] ?? null;
		//the lists are normally the same array, which makes this comparison free
		if($entry !== null && $entry[0] > $now && $entry[1] === $randomTickBlocks){
			$result = [];
			foreach($entry[2] as $y){
				$result[$y] = $chunk->getSubChunk($y);
			}
			return $result;
		}

		$result = self::find($chunk, $randomTickBlocks);
		//chunks expire at different moments, so that they are not all read again in the same tick
		$age = self::MAX_AGE_NS - (spl_object_id($chunk) % 500) * 1_000_000;
		$cache[$chunk] = [$now + $age, $randomTickBlocks, array_keys($result)];
		return $result;
	}

	/**
	 * @param true[] $randomTickBlocks
	 * @phpstan-param array<int, true> $randomTickBlocks
	 *
	 * @return SubChunk[]
	 * @phpstan-return array<int, SubChunk>
	 */
	private static function find(Chunk $chunk, array $randomTickBlocks) : array{
		$result = [];
		foreach($chunk->getSubChunks() as $y => $subChunk){
			$layers = $subChunk->getBlockLayers();
			if(isset($layers[0])){ //only the first layer is ticked
				foreach($layers[0]->getPalette() as $stateId){
					if(isset($randomTickBlocks[$stateId])){
						$result[$y] = $subChunk;
						break;
					}
				}
			}
		}
		return $result;
	}
}
