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
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function abs;
use function array_keys;
use function array_pop;
use function array_reverse;
use function count;
use function hrtime;
use function implode;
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
 * When the memory PHP is really using reaches start-percent of the hard limit (`memory.chunk-memory-guard` in
 * pocketmine.yml, 55% by default), this unloads chunks that have been unused for one to two seconds instead of 30,
 * oldest first and taking turns between worlds, every tick within a budget (UNLOADS_PER_TICK chunks and a time that
 * grows with the pressure, much more when the allocated memory nears the limit), and stops below stop-percent (50%).
 * Unloads go through World::unloadChunk(), so chunks are saved and ChunkUnloadEvent is fired as usual (an exception
 * from saving or from a plugin propagates exactly as it does from upstream's own unloads); a chunk whose unload a
 * plugin cancels is left alone for REFUSED_RETRY_TICKS. Never touched: chunks with a chunk loader (players,
 * population in progress), spawn chunks, locked chunks, and chunks with unsaved block or biome changes in a world
 * whose autosave is off (upstream discards those on unload too, but only after 30 s; entity and tile changes do not
 * mark a chunk dirty, so they are not covered). Below the threshold, and with the setting off, nothing changes.
 */
final class ChunkMemoryGuard{
	/** At most this many unloads per tick (the same number World::unloadChunks() allows)... */
	public const UNLOADS_PER_TICK = 96;
	/**
	 * ...and at most this much time per tick. Every unload also saves the chunk (about 1 ms for a freshly generated one),
	 * so the time allowed grows with the pressure: MIN_MS_PER_TICK at start-percent, MAX_MS_PER_TICK from
	 * FULL_PRESSURE_SPAN above it. Under light pressure ticks stay smooth; when players generate terrain faster than it
	 * can be saved, the server gets slower (lower TPS) instead of running out of memory.
	 */
	public const MIN_MS_PER_TICK = 5.0;
	public const MAX_MS_PER_TICK = 50.0;
	public const FULL_PRESSURE_SPAN = 0.15;
	/**
	 * memory_limit is enforced on the memory PHP has allocated, which after a lot of chunk churn is up to ~40% more than
	 * the memory in use (fragmentation). When the allocated memory reaches this fraction of the limit, the time limit
	 * goes up to EMERGENCY_MS_PER_TICK: ticks get long, which also slows down chunk requests and generation (they are
	 * per tick), until the unloads catch up. 10 players at 40 blocks/s crashed after 85 s with 50 ms per tick.
	 */
	public const EMERGENCY_ALLOCATED_FRACTION = 0.80;
	public const EMERGENCY_MS_PER_TICK = 150.0;
	/**
	 * Looking for unused chunks walks every loaded chunk, so it is done at most once per second. A chunk is only
	 * unloaded when two scans in a row found it unused, so it has been unused for at least this long.
	 */
	public const SCAN_EVERY_TICKS = 20;
	/** A chunk whose unload was cancelled (ChunkUnloadEvent) is not tried again for this long (30 s). */
	public const REFUSED_RETRY_TICKS = 600;
	/** At most one warning per this many seconds, and only when chunks were unloaded since the previous one. */
	public const WARN_EVERY_SECONDS = 600;

	public const RESULT_UNLOADED = 1;
	public const RESULT_REFUSED = 2;
	public const RESULT_SKIPPED = 3;

	private static ?ChunkMemoryGuardSettings $settings = null;
	private static bool $active = false;
	private static int $ticks = 0;
	private static int $lastScan = -self::SCAN_EVERY_TICKS;
	/**
	 * world id => hashes of chunks to unload, the next one at the end (array_pop)
	 * @var int[][]
	 * @phpstan-var array<int, list<int>>
	 */
	private static array $queues = [];
	/**
	 * world id => chunk hash => true: the chunks the previous scan found unused
	 * @var true[][]
	 * @phpstan-var array<int, array<int, true>>
	 */
	private static array $previousUnused = [];
	/**
	 * world id => chunk hash => tick from which it may be tried again
	 * @var int[][]
	 * @phpstan-var array<int, array<int, int>>
	 */
	private static array $refusedUntil = [];
	private static bool $warningPending = false;
	private static float $lastWarning = -self::WARN_EVERY_SECONDS;
	private static int $unloaded = 0;
	private static int $unloadedSinceWarning = 0;
	private static int $refused = 0;
	private static int $unloadNs = 0;
	private static int $scanNs = 0;
	private static ?string $cachedIni = null;
	private static int $cachedLimit = 0;

	private function __construct(){
		//NOOP
	}

	/**
	 * Hook for FenixHooks::onTick(). While memory is fine this only reads PHP's memory counter; with the setting off it
	 * does nothing at all.
	 */
	public static function tick(Server $server) : void{
		$settings = self::$settings ??= self::loadSettings($server);
		if(!$settings->enabled || !$server->isRunning()){
			return;
		}
		++self::$ticks;
		$limit = self::memoryLimitBytes();
		$used = memory_get_usage(false);
		$active = self::shouldBeActive($settings, self::$active, $used, $limit);
		if($active !== self::$active){
			self::$active = $active;
			self::$queues = [];
			self::$previousUnused = [];
			if($active){
				self::$warningPending = true;
			}else{
				self::$refusedUntil = [];
				$server->getLogger()->debug("Chunk memory guard: main-thread memory back below the stop threshold (" . intdiv($used, 1048576) . " MB), " . self::$unloaded . " chunks unloaded early so far");
			}
		}
		if(!self::$active){
			return;
		}
		self::maybeWarn($server, $used, $limit);

		if(count(self::$queues) === 0){
			if(self::$ticks - self::$lastScan < self::SCAN_EVERY_TICKS){
				return;
			}
			self::$lastScan = self::$ticks;
			$scanStart = hrtime(true);
			self::$queues = self::scan($server);
			self::$scanNs += hrtime(true) - $scanStart;
		}

		$start = hrtime(true);
		$deadline = $start + (int) (self::budgetMilliseconds($settings, $used, $limit, memory_get_usage(true)) * 1e6);
		$worldManager = $server->getWorldManager();
		$result = self::unloadFromQueues(
			self::$queues,
			static function(int $worldId, int $hash) use ($worldManager) : int{
				$world = $worldManager->getWorld($worldId);
				if($world === null || !$world->isLoaded()){
					return self::RESULT_SKIPPED;
				}
				World::getXZ($hash, $x, $z);
				if(!$world->isChunkLoaded($x, $z) || !self::isUnloadable($world, $x, $z)){
					return self::RESULT_SKIPPED;
				}
				// unloadChunk() saves the chunk (when autosave is on) and fires ChunkUnloadEvent, like upstream's unloads
				return $world->unloadChunk($x, $z, true) ? self::RESULT_UNLOADED : self::RESULT_REFUSED;
			},
			self::UNLOADS_PER_TICK,
			static fn() : bool => hrtime(true) < $deadline
		);
		foreach($result["refused"] as [$worldId, $hash]){
			self::$refusedUntil[$worldId][$hash] = self::$ticks + self::REFUSED_RETRY_TICKS;
		}
		self::$unloaded += $result["unloaded"];
		self::$unloadedSinceWarning += $result["unloaded"];
		self::$refused += count($result["refused"]);
		self::$unloadNs += hrtime(true) - $start;
	}

	private static function loadSettings(Server $server) : ChunkMemoryGuardSettings{
		$settings = ChunkMemoryGuardSettings::fromConfig($server->getConfigGroup());
		if(count($settings->problems) > 0){
			$server->getLogger()->warning("pocketmine.yml: invalid value for " . implode(", ", $settings->problems) . "; using the default");
		}
		return $settings;
	}

	private static function maybeWarn(Server $server, int $used, int $limit) : void{
		if(!self::$warningPending && self::$unloadedSinceWarning === 0){
			return; // active but nothing to do (memory outside chunks is above the threshold): stay quiet
		}
		$now = microtime(true);
		if($now - self::$lastWarning < self::WARN_EVERY_SECONDS){
			return;
		}
		self::$lastWarning = $now;
		self::$warningPending = false;
		$lang = new FenixLanguage($server->getLanguage()->getLang());
		$server->getLogger()->warning($lang->get("pocketmine.fenix.world.memoryGuard", [
			"used" => (string) intdiv($used, 1048576),
			"limit" => (string) intdiv($limit, 1048576),
			"unloaded" => (string) self::$unloadedSinceWarning,
		]));
		self::$unloadedSinceWarning = 0;
	}

	/**
	 * Chunks the guard may unload: no chunk loader (players, population in progress, plugins), not a spawn chunk, not
	 * locked, and, in a world whose autosave is off, no unsaved block or biome changes (unloading discards them;
	 * upstream does the same, but only after 30 s).
	 *
	 * @param bool|null $terrainDirty null when the chunk is not loaded
	 */
	public static function mayUnload(bool $inUse, bool $spawnChunk, bool $locked, bool $autoSave, ?bool $terrainDirty) : bool{
		if($inUse || $spawnChunk || $locked || $terrainDirty === null){
			return false;
		}
		return $autoSave || !$terrainDirty;
	}

	private static function isUnloadable(World $world, int $x, int $z, ?bool $spawnChunk = null) : bool{
		return self::mayUnload(
			$world->isChunkInUse($x, $z),
			$spawnChunk ?? $world->isSpawnChunk($x, $z),
			$world->isChunkLocked($x, $z),
			$world->getAutoSave(),
			$world->getChunk($x, $z)?->isTerrainDirty()
		);
	}

	/**
	 * @return int[][] world id => chunk hashes to unload, the next one at the end
	 * @phpstan-return array<int, list<int>>
	 */
	private static function scan(Server $server) : array{
		$unusedByWorld = [];
		$refused = [];
		foreach($server->getWorldManager()->getWorlds() as $world){
			$worldId = $world->getId();
			$refused[$worldId] = [];
			foreach(self::$refusedUntil[$worldId] ?? [] as $hash => $until){
				if($until > self::$ticks){
					$refused[$worldId][$hash] = $until; // drop the expired ones
				}
			}
			$unused = [];
			// same as World::isSpawnChunk(), computed once per world instead of once per chunk
			$spawn = $world->getSpawnLocation();
			$spawnX = ((int) $spawn->x) >> Chunk::COORD_BIT_SIZE;
			$spawnZ = ((int) $spawn->z) >> Chunk::COORD_BIT_SIZE;
			foreach($world->getLoadedChunks() as $hash => $_){
				if(isset($refused[$worldId][$hash])){
					continue;
				}
				World::getXZ($hash, $x, $z);
				if(self::isUnloadable($world, $x, $z, abs($x - $spawnX) <= 1 && abs($z - $spawnZ) <= 1)){
					$unused[] = $hash;
				}
			}
			$unusedByWorld[$worldId] = $unused;
		}
		self::$refusedUntil = $refused; // also forgets worlds that were unloaded
		[$queues, self::$previousUnused] = self::selectCandidates($unusedByWorld, self::$previousUnused);
		return $queues;
	}

	/**
	 * Only chunks the previous scan also found unused are candidates (so a chunk is unused for at least one scan
	 * interval before it goes, which spares chunks a plugin loads and uses for a moment). Within a world the order is
	 * the order the chunks were loaded in, oldest first.
	 *
	 * @param int[][]  $unusedByWorld world id => unused chunk hashes in load order
	 * @param true[][] $previous      world id => chunk hash => true, from the previous scan
	 * @phpstan-param array<int, list<int>>          $unusedByWorld
	 * @phpstan-param array<int, array<int, true>>   $previous
	 *
	 * @return array{0: int[][], 1: true[][]} the queues (world id => hashes, next one at the end) and the new "previous"
	 * @phpstan-return array{0: array<int, list<int>>, 1: array<int, array<int, true>>}
	 */
	public static function selectCandidates(array $unusedByWorld, array $previous) : array{
		$queues = [];
		$seen = [];
		foreach($unusedByWorld as $worldId => $hashes){
			$queue = [];
			$seen[$worldId] = [];
			foreach($hashes as $hash){
				$seen[$worldId][$hash] = true;
				if(isset($previous[$worldId][$hash])){
					$queue[] = $hash;
				}
			}
			if(count($queue) > 0){
				$queues[$worldId] = array_reverse($queue);
			}
		}
		return [$queues, $seen];
	}

	/**
	 * Takes one chunk from each world's queue in turn and hands it to $unload, until UNLOADS_PER_TICK unloads were
	 * attempted, time is up or the queues are empty. Skipped chunks (no longer loaded, in use again...) do not count
	 * against the number. Always terminates: every step removes one entry.
	 *
	 * @param int[][] $queues world id => chunk hashes, next one at the end; consumed
	 * @phpstan-param array<int, list<int>> $queues
	 * @phpstan-param \Closure(int, int) : int $unload returns RESULT_UNLOADED, RESULT_REFUSED or RESULT_SKIPPED
	 * @phpstan-param \Closure() : bool $timeLeft
	 *
	 * @return array{unloaded: int, refused: list<array{0: int, 1: int}>}
	 */
	public static function unloadFromQueues(array &$queues, \Closure $unload, int $maxAttempts, \Closure $timeLeft) : array{
		$unloaded = 0;
		$refused = [];
		$attempts = 0;
		while(count($queues) > 0){
			foreach(array_keys($queues) as $worldId){
				if($attempts >= $maxAttempts || !$timeLeft()){
					break 2;
				}
				$hash = array_pop($queues[$worldId]);
				if(count($queues[$worldId]) === 0){
					unset($queues[$worldId]);
				}
				if($hash === null){
					continue;
				}
				$r = $unload($worldId, $hash);
				if($r === self::RESULT_SKIPPED){
					continue;
				}
				$attempts++;
				if($r === self::RESULT_UNLOADED){
					$unloaded++;
				}else{
					$refused[] = [$worldId, $hash];
				}
			}
		}
		return ["unloaded" => $unloaded, "refused" => $refused];
	}

	/**
	 * Time allowed for unloading in one tick: grows with the memory in use from start-percent on, and jumps to
	 * EMERGENCY_MS_PER_TICK when the memory PHP has allocated nears the limit.
	 */
	public static function budgetMilliseconds(ChunkMemoryGuardSettings $settings, int $usedBytes, int $limitBytes, int $allocatedBytes = 0) : float{
		if($limitBytes <= 0){
			return 0.0;
		}
		if($allocatedBytes >= $limitBytes * self::EMERGENCY_ALLOCATED_FRACTION){
			return self::EMERGENCY_MS_PER_TICK;
		}
		$pressure = ($usedBytes / $limitBytes - $settings->startFraction) / self::FULL_PRESSURE_SPAN;
		$pressure = max(0.0, min(1.0, $pressure));
		return self::MIN_MS_PER_TICK + (self::MAX_MS_PER_TICK - self::MIN_MS_PER_TICK) * $pressure;
	}

	/**
	 * Starts at the start fraction of the limit, stops below the stop fraction (the gap avoids switching on and off
	 * every second). Never active without a limit or with the setting off.
	 */
	public static function shouldBeActive(ChunkMemoryGuardSettings $settings, bool $active, int $usedBytes, int $limitBytes) : bool{
		if(!$settings->enabled || $limitBytes <= 0){
			return false;
		}
		return $usedBytes >= $limitBytes * ($active ? $settings->stopFraction : $settings->startFraction);
	}

	/** The PHP memory limit of the main thread in bytes (set from memory.main-hard-limit); 0 when unlimited or unknown. */
	public static function memoryLimitBytes(?string $iniValue = null) : int{
		$value = $iniValue ?? ini_get("memory_limit");
		if($iniValue === null && $value === self::$cachedIni){
			return self::$cachedLimit;
		}
		$bytes = 0;
		if(is_string($value) && preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/i', $value, $m) === 1){
			$number = (int) $m[1];
			$bytes = match(strtoupper($m[2])){
				"K" => $number * 1024,
				"M" => $number * 1048576,
				"G" => $number * 1073741824,
				default => $number,
			};
		}
		if($iniValue === null){
			self::$cachedIni = $value;
			self::$cachedLimit = $bytes;
		}
		return $bytes;
	}

	/** The settings in use (read from pocketmine.yml on the first tick), or null before the first tick. */
	public static function getSettings() : ?ChunkMemoryGuardSettings{
		return self::$settings;
	}

	/** Chunks unloaded early since the server started. */
	public static function getUnloadedCount() : int{
		return self::$unloaded;
	}

	/** Unloads a plugin cancelled (ChunkUnloadEvent) since the server started. */
	public static function getRefusedCount() : int{
		return self::$refused;
	}

	/** Milliseconds spent unloading since the server started. */
	public static function getUnloadMilliseconds() : float{
		return self::$unloadNs / 1e6;
	}

	/** Milliseconds spent looking for unused chunks since the server started. */
	public static function getScanMilliseconds() : float{
		return self::$scanNs / 1e6;
	}

	public static function isActive() : bool{
		return self::$active;
	}

	/**
	 * @internal for tests
	 */
	public static function reset(?ChunkMemoryGuardSettings $settings = null) : void{
		self::$settings = $settings;
		self::$active = false;
		self::$ticks = 0;
		self::$lastScan = -self::SCAN_EVERY_TICKS;
		self::$queues = [];
		self::$previousUnused = [];
		self::$refusedUntil = [];
		self::$warningPending = false;
		self::$lastWarning = -self::WARN_EVERY_SECONDS;
		self::$unloaded = 0;
		self::$unloadedSinceWarning = 0;
		self::$refused = 0;
		self::$unloadNs = 0;
		self::$scanNs = 0;
	}
}
