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
use pocketmine\block\Block;
use pocketmine\block\BlockBreakInfo;
use pocketmine\block\BlockIdentifier;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BlockTypeInfo;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use pocketmine\world\World;
use function array_keys;
use function count;
use function mt_rand;
use function mt_srand;

class RandomTickSectionsTest extends TestCase{
	private const CHUNK_X = 3;
	private const CHUNK_Z = -2;
	private const PICKS = 200;

	private World $world;
	private RandomTickRecorder $crop;
	private Block $stone;

	protected function setUp() : void{
		//World::__construct() needs a running Server; tickChunk() only needs these
		$this->crop = new RandomTickRecorder(new BlockIdentifier(BlockTypeIds::newId()), "Crop", new BlockTypeInfo(BlockBreakInfo::instant()));
		$this->stone = new Block(new BlockIdentifier(BlockTypeIds::newId()), "Stone", new BlockTypeInfo(BlockBreakInfo::instant()));
		RandomTickRecorder::$ticked = [];

		$registry = (new \ReflectionClass(RuntimeBlockStateRegistry::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(RuntimeBlockStateRegistry::class, "fullList"))->setValue($registry, [
			$this->crop->getStateId() => $this->crop,
			$this->stone->getStateId() => $this->stone,
		]);
		$this->world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$this->setWorldProperty("blockStateRegistry", $registry);
		$this->setWorldProperty("tickedBlocksPerSubchunkPerTick", self::PICKS);
		$this->world->addRandomTickedBlock($this->crop);
	}

	private function setWorldProperty(string $name, mixed $value) : void{
		(new \ReflectionProperty(World::class, $name))->setValue($this->world, $value);
	}

	/** What World::setChunk() does with the chunk list. */
	private function useChunk(Chunk $chunk) : void{
		$this->setWorldProperty("chunks", [World::chunkHash(self::CHUNK_X, self::CHUNK_Z) => $chunk]);
	}

	/**
	 * @return string[] positions of the blocks that were ticked
	 * @phpstan-return list<string>
	 */
	private function tick() : array{
		RandomTickRecorder::$ticked = [];
		(new \ReflectionMethod(World::class, "tickChunk"))->invoke($this->world, self::CHUNK_X, self::CHUNK_Z);
		return RandomTickRecorder::$ticked;
	}

	private function filled(int ...$cropSections) : Chunk{
		$chunk = new Chunk([], true);
		for($y = 0; $y < 6; ++$y){
			self::fill($chunk->getSubChunk($y), $this->stone);
		}
		foreach($cropSections as $y){
			self::fill($chunk->getSubChunk($y), $this->crop);
		}
		$chunk->clearTerrainDirtyFlags(); //as if it was just loaded or saved
		return $chunk;
	}

	private static function fill(SubChunk $subChunk, Block $block) : void{
		for($i = 0; $i < 4096; ++$i){
			$subChunk->setBlockStateId($i & 15, ($i >> 4) & 15, $i >> 8, $block->getStateId());
		}
	}

	/**
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	private function sections(Chunk $chunk) : array{
		return array_keys(RandomTickSections::get($chunk, [$this->crop->getStateId() => true]));
	}

	public function testOnlySectionsWithRandomTickBlocks() : void{
		$chunk = $this->filled(2, 4);
		self::assertSame([2, 4], $this->sections($chunk));
		self::assertSame([2, 4], $this->sections($chunk), "remembered");
		self::assertSame($chunk->getSubChunk(2), RandomTickSections::get($chunk, [$this->crop->getStateId() => true])[2]);
		self::assertSame([], $this->sections(new Chunk([], true)));
	}

	public function testSameTicksAsWithoutTheFilterForTheSameRandomSeed() : void{
		$chunk = $this->filled();
		mt_srand(42);
		foreach([1, 3, 4] as $y){
			for($i = 0; $i < 700; ++$i){
				$chunk->setBlockStateId(mt_rand(0, 15), $y * 16 + mt_rand(0, 15), mt_rand(0, 15), $this->crop->getStateId());
			}
		}
		$this->useChunk($chunk);
		foreach(["changed", "saved", "remembered"] as $state){
			//upstream's loop, without the sections in which not one of the 4096 blocks ticks: those only use up random numbers
			$expected = [];
			mt_srand(7);
			foreach($chunk->getSubChunks() as $sectionY => $subChunk){
				$hasCrop = false;
				for($i = 0; $i < 4096; ++$i){
					$hasCrop = $hasCrop || $subChunk->getBlockStateId($i & 15, ($i >> 4) & 15, $i >> 8) === $this->crop->getStateId();
				}
				$k = 0;
				for($i = 0; $hasCrop && $i < self::PICKS; ++$i){
					if(($i % 5) === 0){
						$k = mt_rand(0, (1 << 60) - 1);
					}
					$x = $k & 15;
					$y = ($k >> 4) & 15;
					$z = ($k >> 8) & 15;
					$k >>= 12;
					if($subChunk->getBlockStateId($x, $y, $z) === $this->crop->getStateId()){
						$expected[] = (self::CHUNK_X * 16 + $x) . ":" . ($sectionY * 16 + $y) . ":" . (self::CHUNK_Z * 16 + $z);
					}
				}
			}
			mt_srand(7);
			self::assertSame($expected, $this->tick(), $state);
			self::assertGreaterThan(20, count($expected));
			$chunk->clearTerrainDirtyFlags();
		}
		mt_srand();
	}

	public function testRandomTickedBlockAddedWhileRunning() : void{
		$this->useChunk($this->filled(2));
		$this->world->removeRandomTickedBlock($this->crop);
		self::assertSame([], $this->tick());
		$this->world->addRandomTickedBlock($this->crop);
		self::assertCount(self::PICKS, $this->tick());
	}

	public function testReplacedChunk() : void{
		$this->useChunk($this->filled());
		self::assertSame([], $this->tick());
		$this->useChunk($this->filled(5));
		self::assertCount(self::PICKS, $this->tick());
	}

	public function testReplacedSubChunk() : void{
		$chunk = $this->filled();
		$this->useChunk($chunk);
		self::assertSame([], $this->tick());
		$chunk->setSubChunk(1, $this->filled(1)->getSubChunk(1));
		self::assertCount(self::PICKS, $this->tick());
		$chunk->clearTerrainDirtyFlags();
		$chunk->setSubChunk(1, null);
		$chunk->clearTerrainDirtyFlags();
		self::assertSame([], $this->tick());
	}

	public function testBlockPlacedInAnEmptySection() : void{
		$chunk = $this->filled();
		self::assertSame([], $this->sections($chunk));
		$chunk->setBlockStateId(1, 200, 1, $this->crop->getStateId());
		self::assertSame([12], $this->sections($chunk), "from the next tick on");
		$chunk->clearTerrainDirtyFlags();
		self::assertSame([12], $this->sections($chunk), "still known after the chunk was saved");
	}

	public function testLookingDoesNotHideUnsavedChanges() : void{
		$chunk = $this->filled();
		$this->sections($chunk);
		self::assertFalse($chunk->isTerrainDirty());
		$chunk->setBlockStateId(1, 1, 1, $this->crop->getStateId());
		$this->sections($chunk);
		self::assertTrue($chunk->getTerrainDirtyFlag(Chunk::DIRTY_FLAG_BLOCKS), "World must still save the chunk");
		self::assertFalse($chunk->getTerrainDirtyFlag(Chunk::DIRTY_FLAG_BIOMES));
	}

	public function testNoSectionIsEverMissed() : void{
		mt_srand(99);
		$chunk = $this->filled();
		for($round = 0; $round < 300; ++$round){
			$y = mt_rand(-64, 319);
			$chunk->setBlockStateId(mt_rand(0, 15), $y, mt_rand(0, 15), (mt_rand(0, 2) === 0 ? $this->crop : $this->stone)->getStateId());
			if(mt_rand(0, 9) === 0){
				$chunk->collectGarbage();
			}
			$sections = RandomTickSections::get($chunk, [$this->crop->getStateId() => true]);
			foreach($chunk->getSubChunks() as $sectionY => $subChunk){
				if(isset($sections[$sectionY])){
					continue; //being on the list without need is allowed
				}
				foreach($subChunk->getBlockLayers() as $layer){
					self::assertNotContains($this->crop->getStateId(), $layer->getPalette(), "section $sectionY, round $round");
				}
			}
			if(mt_rand(0, 4) === 0){
				$chunk->clearTerrainDirtyFlags();
			}
		}
		mt_srand();
	}
}

final class RandomTickRecorder extends Block{
	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	public static array $ticked = [];

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		self::$ticked[] = $this->position->getFloorX() . ":" . $this->position->getFloorY() . ":" . $this->position->getFloorZ();
	}
}
