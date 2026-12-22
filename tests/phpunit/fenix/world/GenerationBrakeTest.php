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
use pocketmine\math\Vector3;
use pocketmine\world\ChunkLoader;
use pocketmine\world\ChunkLockId;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\WorldData;
use pocketmine\world\format\io\WritableWorldProvider;
use pocketmine\world\generator\executor\GeneratorExecutor;
use pocketmine\world\World;
use pocketmine\world\WorldManager;
use pocketmine\world\WorldTimings;
use function array_key_first;
use function array_keys;
use function count;

/**
 * The brake on new terrain (ChunkMemoryGuard::populationLimit()) on the population queue of a real World, with a generator
 * that finishes a chunk when the test says so.
 */
class GenerationBrakeTest extends TestCase{
	private const MB = 1048576;
	private const MEMORY_FINE = 400;
	private const MEMORY_NEARLY_FULL = 700;

	private HeldExecutor $executor;
	private World $world;
	private ChunkLoader $player;
	/** @var int[] X of the chunks that were delivered, in that order */
	private array $delivered = [];

	protected function setUp() : void{
		ChunkMemoryGuard::reset();
		$data = self::createStub(WorldData::class);
		$data->method("getSpawn")->willReturn(new Vector3(1000000, 64, 1000000));
		$provider = self::createStub(WritableWorldProvider::class);
		$provider->method("getWorldData")->willReturn($data);
		$provider->method("loadChunk")->willReturn(null);

		$class = new \ReflectionClass(World::class);
		$this->executor = new HeldExecutor();
		$this->world = $class->newInstanceWithoutConstructor(); // the constructor needs a running Server
		foreach([
			"folderName" => "brake",
			"displayName" => "brake",
			"worldId" => 1,
			"logger" => self::createStub(\Logger::class),
			"provider" => $provider,
			"generatorExecutor" => $this->executor,
			"chunkPopulationRequestQueue" => new \SplQueue(),
			"maxConcurrentChunkPopulationTasks" => 32,
		] as $name => $value){
			$class->getProperty($name)->setValue($this->world, $value);
		}
		$class->getProperty("timings")->setValue($this->world, new WorldTimings($this->world));
		$this->player = new class implements ChunkLoader{};
		$this->delivered = [];
	}

	protected function tearDown() : void{
		ChunkMemoryGuard::reset();
	}

	/**
	 * One second of server ticks with this much of a limit of 1000 MB in use.
	 */
	private function second(int $usedMb) : void{
		$worldManager = self::createStub(WorldManager::class);
		$worldManager->method("getWorlds")->willReturn([$this->world]);
		$worlds = new BrakeTestWorlds(new ChunkMemoryGuardWorldManager($worldManager));
		for($i = 0; $i < ChunkMemoryGuard::SCAN_EVERY_TICKS; $i++){
			ChunkMemoryGuard::step(1000 * self::MB, $usedMb * self::MB, ($usedMb + 100) * self::MB, 1000.0, $worlds, self::createStub(\Logger::class), static fn(string $key, array $params) : string => $key);
		}
	}

	private function playerRequests(int ...$chunksX) : void{
		foreach($chunksX as $x){
			$this->world->registerChunkLoader($this->player, $x, 0);
			$this->world->requestChunkPopulation($x, 0, $this->player)->onCompletion(function() use ($x) : void{
				$this->delivered[] = $x;
			}, static function() : void{});
		}
	}

	private function finishEverything() : void{
		while(count($this->executor->running) > 0){
			$this->executor->finishNext();
		}
	}

	public function testWithoutTheBrakeTheConfiguredLimitApplies() : void{
		$this->second(self::MEMORY_FINE);
		for($x = 0; $x < 400; $x += 10){
			$this->playerRequests($x);
		}
		self::assertCount(32, $this->executor->running);
		$this->finishEverything();
		self::assertCount(40, $this->delivered);
	}

	public function testWithTheBrakeChunksComeOneByOneInTheOrderOfTheRequests() : void{
		$this->second(self::MEMORY_NEARLY_FULL);
		$this->playerRequests(0, 10, 20, 30);
		self::assertSame(["0:0"], array_keys($this->executor->running));
		$this->executor->finishNext();
		self::assertSame(["10:0"], array_keys($this->executor->running));
		$this->finishEverything();
		self::assertSame([0, 10, 20, 30], $this->delivered);
	}

	public function testWaitingRequestsGoOnWhenTheBrakeEnds() : void{
		$this->second(self::MEMORY_NEARLY_FULL);
		$this->playerRequests(0, 10, 20, 30);
		self::assertCount(1, $this->executor->running);
		$this->second(self::MEMORY_FINE);
		self::assertCount(4, $this->executor->running, "without waiting for the one that is running");
	}

	public function testAPluginThatDiscardsAChunkCannotStopTheQueue() : void{
		$this->second(self::MEMORY_NEARLY_FULL);
		$this->world->setChunk(0, 0, new Chunk([], false)); // came in as a neighbour of an earlier population
		$this->playerRequests(0, 10, 20);
		$this->world->unloadChunk(0, 0, false); // while it is being populated: World drops the result without looking at its queue
		$this->finishEverything();
		$this->second(self::MEMORY_NEARLY_FULL);
		$this->finishEverything();
		self::assertSame([10, 20], $this->delivered);
	}

	public function testAPluginThatLocksAChunkCannotStopTheQueue() : void{
		$this->second(self::MEMORY_NEARLY_FULL);
		$this->playerRequests(0, 10);
		$lock = new ChunkLockId();
		$this->world->lockChunk(11, 0, $lock);
		$this->finishEverything();
		self::assertSame([0], $this->delivered, "10:0 needs its neighbour, which is locked");
		$this->second(self::MEMORY_FINE); // the brake ends while the plugin still holds the lock
		self::assertCount(0, $this->executor->running);
		$this->world->unlockChunk(11, 0, $lock);
		$this->second(self::MEMORY_FINE);
		$this->finishEverything();
		self::assertSame([0, 10], $this->delivered);
	}

	/**
	 * A plugin that generates one chunk after the other, asking for the next one when the last one is done, must not take
	 * the only place every time.
	 */
	public function testAPluginGeneratingChunkAfterChunkDoesNotKeepPlayersWaiting() : void{
		$this->second(self::MEMORY_NEARLY_FULL);
		$next = function(int $i) use (&$next) : void{
			$this->world->requestChunkPopulation(100 + $i * 5, 0, null)->onCompletion(static fn() => $next($i + 1), static function() : void{});
		};
		$next(0);
		$this->playerRequests(0, 10);
		for($i = 0; $i < 4; $i++){
			$this->executor->finishNext();
		}
		self::assertSame([0, 10], $this->delivered);
	}

	/**
	 * The same with orderChunkPopulation(), which has no limit and does not look at the queue.
	 */
	public function testAPluginOrderingChunkAfterChunkDoesNotKeepPlayersWaiting() : void{
		$this->second(self::MEMORY_NEARLY_FULL);
		$next = function(int $i) use (&$next) : void{
			$this->world->orderChunkPopulation(100 + $i * 5, 0, null)->onCompletion(static fn() => $next($i + 1), static function() : void{});
		};
		$next(0);
		$this->playerRequests(0, 10);
		$this->second(self::MEMORY_NEARLY_FULL);
		for($i = 0; $i < 3; $i++){
			$this->executor->finishNext();
		}
		self::assertSame([0, 10], $this->delivered);
	}
}

/**
 * Keeps every population running until the test finishes it, as the async workers do.
 */
final class HeldExecutor implements GeneratorExecutor{
	/**
	 * "x:z" => finishes it
	 * @var \Closure[]
	 * @phpstan-var array<string, \Closure() : void>
	 */
	public array $running = [];

	public function populate(int $chunkX, int $chunkZ, ?Chunk $centerChunk, array $adjacentChunks, \Closure $onCompletion) : void{
		$this->running["$chunkX:$chunkZ"] = static function() use ($adjacentChunks, $onCompletion) : void{
			$adjacent = [];
			foreach($adjacentChunks as $hash => $chunk){
				$adjacent[$hash] = $chunk ?? new Chunk([], false);
			}
			$onCompletion(new Chunk([], true), $adjacent);
		};
	}

	/**
	 * Finishes the one that was started first.
	 */
	public function finishNext() : void{
		$key = array_key_first($this->running);
		if($key === null){
			throw new \LogicException("No population is running");
		}
		$finish = $this->running[$key];
		unset($this->running[$key]);
		$finish();
	}

	public function shutdown() : void{
		//NOOP
	}
}

/**
 * The guard's view of the worlds with nothing to unload: only the population queue is the real thing here.
 */
final class BrakeTestWorlds implements ChunkMemoryGuardWorlds{
	public function __construct(
		private ChunkMemoryGuardWorldManager $real
	){}

	public function findUnloadable(array $skip) : array{
		return [];
	}

	public function unload(int $worldId, int $chunkHash) : int{
		return ChunkMemoryGuard::RESULT_SKIPPED;
	}

	public function continuePopulation() : void{
		$this->real->continuePopulation();
	}
}
