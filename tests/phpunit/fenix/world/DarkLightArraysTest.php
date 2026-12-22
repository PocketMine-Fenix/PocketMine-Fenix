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
use pocketmine\block\VanillaBlocks;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\LightArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\light\LightPopulationTask;

/**
 * Light arrays that are completely dark are not kept (2.5 KB each, about 31 of the 48 in a normal chunk), and the light
 * levels stay the same.
 */
class DarkLightArraysTest extends TestCase{

	/**
	 * Lights the chunk the way World::orderLightPopulation() does.
	 *
	 * @return LightArray[][] [block light, sky light], as calculated
	 * @phpstan-return array{array<int, LightArray>, array<int, LightArray>}
	 */
	private static function light(Chunk $chunk) : array{
		$result = [[], []];
		$task = new LightPopulationTask($chunk, function(array $blockLight, array $skyLight, array $heightMap) use ($chunk, &$result) : void{
			foreach($blockLight as $y => $lightArray){
				$chunk->getSubChunk($y)->setBlockLightArray($lightArray);
			}
			foreach($skyLight as $y => $lightArray){
				$chunk->getSubChunk($y)->setBlockSkyLightArray($lightArray);
			}
			$chunk->setLightPopulated(true);
			$result = [$blockLight, $skyLight];
		});
		$task->onRun();
		$task->onCompletion();
		return $result;
	}

	private static function countStoredArrays(Chunk $chunk) : int{
		$stored = 0;
		foreach(["blockLight", "skyLight"] as $name){
			$property = new \ReflectionProperty(SubChunk::class, $name);
			foreach($chunk->getSubChunks() as $subChunk){
				$stored += $property->getValue($subChunk) !== null ? 1 : 0;
			}
		}
		return $stored;
	}

	/**
	 * @param LightArray[][] $calculated
	 * @phpstan-param array{array<int, LightArray>, array<int, LightArray>} $calculated
	 */
	private static function assertLight(array $calculated, Chunk $chunk) : void{
		self::assertCount(Chunk::MAX_SUBCHUNKS, $calculated[0]);
		self::assertCount(Chunk::MAX_SUBCHUNKS, $calculated[1]);
		foreach($chunk->getSubChunks() as $y => $subChunk){
			self::assertSame($calculated[0][$y]->getData(), $subChunk->getBlockLightArray()->getData(), "block light of subchunk $y");
			self::assertSame($calculated[1][$y]->getData(), $subChunk->getBlockSkyLightArray()->getData(), "sky light of subchunk $y");
		}
	}

	private static function chunkWithLampAt(int $lampY) : Chunk{
		$chunk = new Chunk([], true);
		$stone = VanillaBlocks::STONE()->getStateId();
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				for($y = 0; $y < 64; ++$y){
					$chunk->setBlockStateId($x, $y, $z, $stone);
				}
			}
		}
		$chunk->setBlockStateId(8, $lampY, 8, VanillaBlocks::GLOWSTONE()->getStateId());
		$chunk->setBlockStateId(8, $lampY + 1, 8, VanillaBlocks::AIR()->getStateId());
		return $chunk;
	}

	public function testDarkArraysAreNotStored() : void{
		$chunk = self::chunkWithLampAt(20);
		$calculated = self::light($chunk);
		$notDark = 0;
		foreach($calculated as $arrays){
			foreach($arrays as $array){
				$notDark += $array->isUniform(0) ? 0 : 1;
			}
		}
		self::assertGreaterThan(0, $notDark);
		self::assertLessThan(2 * Chunk::MAX_SUBCHUNKS, $notDark);
		self::assertSame($notDark, self::countStoredArrays($chunk));
		self::assertLight($calculated, $chunk);
	}

	public function testLightingAChunkAgainLeavesNoOldLight() : void{
		$chunk = self::chunkWithLampAt(20);
		self::light($chunk);
		self::assertSame(15, $chunk->getSubChunk(1)->getBlockLightArray()->get(8, 4, 8));

		//the lamp moves to another subchunk, and a roof makes the subchunks above the ground dark
		$chunk->setBlockStateId(8, 20, 8, VanillaBlocks::STONE()->getStateId());
		$chunk->setBlockStateId(8, 21, 8, VanillaBlocks::STONE()->getStateId());
		$chunk->setBlockStateId(8, 52, 8, VanillaBlocks::GLOWSTONE()->getStateId());
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$chunk->setBlockStateId($x, 128, $z, VanillaBlocks::STONE()->getStateId());
			}
		}
		$chunk->setLightPopulated(false);
		$calculated = self::light($chunk);
		self::assertSame(0, $chunk->getSubChunk(1)->getBlockLightArray()->get(8, 4, 8), "no light left where the lamp was");
		self::assertSame(15, $chunk->getSubChunk(3)->getBlockLightArray()->get(8, 4, 8));
		self::assertSame(0, $chunk->getSubChunk(6)->getBlockSkyLightArray()->get(8, 8, 8), "no sky light left under the roof");
		self::assertLight($calculated, $chunk);
	}

	public function testADarkArrayReplacesALitOne() : void{
		$subChunk = (new Chunk([], true))->getSubChunk(0);
		$subChunk->setBlockLightArray(LightArray::fill(7));
		$subChunk->setBlockSkyLightArray(LightArray::fill(15));
		$subChunk->setBlockLightArray(LightArray::fill(0));
		$subChunk->setBlockSkyLightArray(LightArray::fill(0));
		self::assertTrue($subChunk->getBlockLightArray()->isUniform(0));
		self::assertTrue($subChunk->getBlockSkyLightArray()->isUniform(0));
	}
}
