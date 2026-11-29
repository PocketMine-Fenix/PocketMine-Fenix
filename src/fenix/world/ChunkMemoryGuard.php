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

use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\Server;
use pocketmine\world\World;
use function array_pop;
use function array_reverse;
use function count;
use function hrtime;
use function ini_get;
use function intdiv;
use function is_string;
use function max;
use function memory_get_usage;
use function microtime;
use function min;
use function preg_match;
use function strtoupper;

/**
 * Keeps players who move fast over new terrain (elytra with rockets ~33 blocks/s, boats on ice 40-72 blocks/s) from
 * running the main thread out of memory.
 *
 * Upstream unloads a chunk only 30 seconds after the last player left it (World::unloadChunks()). A player crossing
 * new terrain at elytra speed leaves hundreds of chunks per second behind, so tens of thousands of unused chunks pile
 * up and `memory.main-hard-limit` is reached; upstream's own low-memory handling (MemoryManager) only queues more
 * unloads, which wait the same 30 seconds.
 *
 * When the memory PHP is really using reaches START_FRACTION of the hard limit, this unloads chunks that no player or
 * other chunk loader uses, without waiting, oldest first, every tick within a budget (UNLOADS_PER_TICK chunks and a
 * time that grows with the pressure), and stops below STOP_FRACTION. Chunks are saved as usual. Below the threshold nothing changes; chunks in use, spawn chunks and
 * chunks locked for generation (they have loaders) are never touched.
 */
final class ChunkMemoryGuard{
	public const START_FRACTION = 0.55;
	public const STOP_FRACTION = 0.50;
	/** At most this many unloads per tick (the same number World::unloadChunks() allows)... */
	public const UNLOADS_PER_TICK = 96;
	/**
	 * ...and at most this much time per tick. Every unload also saves the chunk (about 1 ms for a freshly generated one),
	 * so the time allowed grows with the pressure: MIN_MS_PER_TICK at START_FRACTION, MAX_MS_PER_TICK from FULL_FRACTION
	 * on. Under light pressure ticks stay smooth; when players generate terrain faster than it can be saved, the server
	 * gets slower (lower TPS) instead of running out of memory.
	 */
	public const MIN_MS_PER_TICK = 5.0;
	public const MAX_MS_PER_TICK = 50.0;
	public const FULL_FRACTION = 0.70;
	/** Looking for unused chunks walks every loaded chunk, so it is done at most once per second. */
	public const REBUILD_EVERY_TICKS = 20;
	private const WARN_EVERY_SECONDS = 60;

	private static bool $active = false;
	private static int $ticks = 0;
	private static int $lastRebuild = -self::REBUILD_EVERY_TICKS;
	/**
	 * @var array{0: World, 1: int, 2: int}[]
	 * @phpstan-var list<array{0: World, 1: int, 2: int}>
	 */
	private static array $candidates = [];
	private static float $lastWarning = 0.0;
	private static int $unloaded = 0;
	private static int $unloadNs = 0;
	private static string|false|null $cachedIni = null;
	private static int $cachedLimit = 0;

	private function __construct(){
		//NOOP
	}

	/**
	 * Hook for FenixHooks::onTick(). While memory is fine this only reads PHP's memory counter.
	 */
	public static function tick(Server $server) : void{
		++self::$ticks;
		$limit = self::memoryLimitBytes();
		$used = memory_get_usage(false);
		$active = self::shouldBeActive(self::$active, $used, $limit);
		if($active !== self::$active){
			self::$active = $active;
			self::$candidates = [];
		}
		if(self::$active && microtime(true) - self::$lastWarning >= self::WARN_EVERY_SECONDS){
			self::$lastWarning = microtime(true);
			$lang = new FenixLanguage($server->getLanguage()->getLang());
			$server->getLogger()->warning($lang->get("pocketmine.fenix.world.memoryGuard", [
				"used" => (string) intdiv($used, 1048576),
				"limit" => (string) intdiv($limit, 1048576),
				"unloaded" => (string) self::$unloaded,
			]));
		}
		if(!self::$active){
			return;
		}
		if(count(self::$candidates) === 0){
			if(self::$ticks - self::$lastRebuild < self::REBUILD_EVERY_TICKS){
				return;
			}
			self::$lastRebuild = self::$ticks;
			self::$candidates = self::findUnusedChunks($server);
		}
		$budget = self::UNLOADS_PER_TICK;
		$start = hrtime(true);
		$deadline = $start + (int) (self::budgetMilliseconds($used, $limit) * 1e6);
		while($budget > 0 && count(self::$candidates) > 0 && hrtime(true) < $deadline){
			[$world, $x, $z] = array_pop(self::$candidates);
			if(!$world->isLoaded() || !$world->isChunkLoaded($x, $z)){
				continue;
			}
			// unloadChunk(safe: true) refuses chunks that gained a loader since the list was made
			if($world->unloadChunk($x, $z, true)){
				self::$unloaded++;
			}
			$budget--;
		}
		self::$unloadNs += hrtime(true) - $start;
	}

	/** Time allowed for unloading in one tick at this memory use. */
	public static function budgetMilliseconds(int $usedBytes, int $limitBytes) : float{
		if($limitBytes <= 0){
			return 0.0;
		}
		$pressure = ($usedBytes / $limitBytes - self::START_FRACTION) / (self::FULL_FRACTION - self::START_FRACTION);
		$pressure = max(0.0, min(1.0, $pressure));
		return self::MIN_MS_PER_TICK + (self::MAX_MS_PER_TICK - self::MIN_MS_PER_TICK) * $pressure;
	}

	/** Milliseconds spent unloading since the server started. */
	public static function getUnloadMilliseconds() : float{
		return self::$unloadNs / 1e6;
	}

	/**
	 * @return array{0: World, 1: int, 2: int}[]
	 * @phpstan-return list<array{0: World, 1: int, 2: int}>
	 */
	private static function findUnusedChunks(Server $server) : array{
		$result = [];
		foreach($server->getWorldManager()->getWorlds() as $world){
			foreach($world->getLoadedChunks() as $hash => $_){
				World::getXZ($hash, $x, $z);
				if(!$world->isChunkInUse($x, $z) && !$world->isSpawnChunk($x, $z)){
					$result[] = [$world, $x, $z];
				}
			}
		}
		// array_pop() takes from the end: reversed, the chunks loaded longest ago go first
		return array_reverse($result);
	}

	/** The PHP memory limit of the main thread in bytes (set from memory.main-hard-limit); 0 when unlimited. */
	public static function memoryLimitBytes(?string $iniValue = null) : int{
		$value = $iniValue ?? ini_get("memory_limit");
		if($iniValue === null && $value === self::$cachedIni){
			return self::$cachedLimit;
		}
		if(!is_string($value) || preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/i', $value, $m) !== 1){
			return 0;
		}
		$number = (int) $m[1];
		$bytes = match(strtoupper($m[2])){
			"K" => $number * 1024,
			"M" => $number * 1048576,
			"G" => $number * 1073741824,
			default => $number,
		};
		if($iniValue === null){
			self::$cachedIni = $value;
			self::$cachedLimit = $bytes;
		}
		return $bytes;
	}

	/**
	 * Starts at START_FRACTION of the limit, stops below STOP_FRACTION (the gap avoids switching on and off every
	 * second). Never active without a limit.
	 */
	public static function shouldBeActive(bool $active, int $usedBytes, int $limitBytes) : bool{
		if($limitBytes <= 0){
			return false;
		}
		return $active ? $usedBytes >= $limitBytes * self::STOP_FRACTION : $usedBytes >= $limitBytes * self::START_FRACTION;
	}

	/** Chunks unloaded early since the guard last switched on. */
	public static function getUnloadedCount() : int{
		return self::$unloaded;
	}

	public static function isActive() : bool{
		return self::$active;
	}

	/**
	 * @internal for tests
	 */
	public static function reset() : void{
		self::$active = false;
		self::$ticks = 0;
		self::$lastRebuild = -self::REBUILD_EVERY_TICKS;
		self::$candidates = [];
		self::$lastWarning = 0.0;
		self::$unloaded = 0;
		self::$unloadNs = 0;
	}
}
