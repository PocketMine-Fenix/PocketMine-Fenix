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

use PHPUnit\Framework\TestCase;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\SubChunk;
use pocketmine\world\generator\executor\ThreadLocalGeneratorContext;
use pocketmine\world\generator\normal\Normal;
use pocketmine\world\generator\PopulationTask;
use pocketmine\world\generator\PopulationUtils;
use pocketmine\world\World;
use function array_map;
use function count;

/**
 * Generated chunks leave the worker compacted, with exactly the blocks and biomes the generator made.
 */
class PopulationTaskCompactionTest extends TestCase{
	private const WORLD_ID = -1;

	protected function tearDown() : void{
		ThreadLocalGeneratorContext::unregister(self::WORLD_ID);
	}

	/**
	 * @return int[][]
	 * @phpstan-return array<string, array{int}>
	 */
	public static function seeds() : array{
		return ["seed 0" => [0], "seed 1234" => [1234], "seed -987654321" => [-987654321]];
	}

	/**
	 * @dataProvider seeds
	 */
	public function testBlocksAndBiomesAreTheSameAndCompact(int $seed) : void{
		$neighbours = [];
		for($x = -1; $x <= 1; ++$x){
			for($z = -1; $z <= 1; ++$z){
				if($x !== 0 || $z !== 0){
					$neighbours[World::chunkHash($x, $z)] = null;
				}
			}
		}
		[$center, $adjacent] = self::generateAndCompare($seed, 3, -5, null, $neighbours);

		//the next chunk to the east: its western neighbours exist already, and only some of them change
		$next = $neighbours;
		foreach([-1, 0, 1] as $z){
			$next[World::chunkHash(-1, $z)] = $z === 0 ? $center : $adjacent[World::chunkHash(0, $z)];
		}
		self::generateAndCompare($seed, 4, -5, $adjacent[World::chunkHash(1, 0)], $next);
	}

	/**
	 * @param Chunk[]|null[] $neighbours
	 * @phpstan-param array<int, Chunk|null> $neighbours
	 *
	 * @return Chunk[]|Chunk[][]
	 * @phpstan-return array{Chunk, array<int, Chunk>}
	 */
	private static function generateAndCompare(int $seed, int $chunkX, int $chunkZ, ?Chunk $chunk, array $neighbours) : array{
		$copy = static function(?Chunk $c) : ?Chunk{
			if($c === null){
				return null;
			}
			$c = FastChunkSerializer::deserializeTerrain(FastChunkSerializer::serializeTerrain($c));
			$c->clearTerrainDirtyFlags();
			return $c;
		};
		[$expected, $expectedNeighbours] = PopulationUtils::populateChunkWithAdjacents(World::Y_MIN, World::Y_MAX, new Normal($seed, ""), $chunkX, $chunkZ, $copy($chunk), array_map($copy, $neighbours));

		ThreadLocalGeneratorContext::register(new ThreadLocalGeneratorContext(new Normal($seed, ""), World::Y_MIN, World::Y_MAX), self::WORLD_ID);
		$result = null;
		$task = new PopulationTask(self::WORLD_ID, $chunkX, $chunkZ, $chunk, $neighbours, function(Chunk $center, array $adjacent) use (&$result) : void{
			$result = [$center, $adjacent];
		});
		$task->onRun();
		$task->onCompletion();
		self::assertNotNull($result);
		[$center, $adjacent] = $result;

		self::assertSameTerrain($expected, $center);
		self::assertCompact($center);
		foreach($expectedNeighbours as $hash => $expectedNeighbour){
			self::assertSame($expectedNeighbour->isTerrainDirty(), isset($adjacent[$hash]), "only neighbours that changed are sent back");
			if(isset($adjacent[$hash])){
				self::assertSameTerrain($expectedNeighbour, $adjacent[$hash]);
				self::assertCompact($adjacent[$hash]);
			}
		}
		return [$center, $adjacent];
	}

	private static function assertSameTerrain(Chunk $expected, Chunk $actual) : void{
		self::assertSame($expected->isPopulated(), $actual->isPopulated());
		foreach($expected->getSubChunks() as $y => $a){
			$b = $actual->getSubChunk($y);
			$differences = 0;
			for($bx = 0; $bx < SubChunk::EDGE_LENGTH; ++$bx){
				for($bz = 0; $bz < SubChunk::EDGE_LENGTH; ++$bz){
					for($by = 0; $by < SubChunk::EDGE_LENGTH; ++$by){
						if($a->getBlockStateId($bx, $by, $bz) !== $b->getBlockStateId($bx, $by, $bz) || $a->getBiomeArray()->get($bx, $by, $bz) !== $b->getBiomeArray()->get($bx, $by, $bz)){
							$differences++;
						}
					}
				}
			}
			self::assertSame(0, $differences, "different blocks or biomes in subchunk $y");
		}
	}

	private static function assertCompact(Chunk $chunk) : void{
		foreach($chunk->getSubChunks() as $y => $subChunk){
			$again = clone $subChunk;
			$again->collectGarbage();
			self::assertCount(count($again->getBlockLayers()), $subChunk->getBlockLayers(), "subchunk $y has an empty layer");
			foreach($again->getBlockLayers() as $i => $layer){
				self::assertSame($layer->getBitsPerBlock(), $subChunk->getBlockLayers()[$i]->getBitsPerBlock(), "blocks of subchunk $y can be smaller");
			}
			self::assertSame($again->getBiomeArray()->getBitsPerBlock(), $subChunk->getBiomeArray()->getBitsPerBlock(), "biomes of subchunk $y can be smaller");
		}
	}
}
