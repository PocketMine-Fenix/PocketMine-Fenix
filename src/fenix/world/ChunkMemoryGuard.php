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
use pocketmine\ServerConfigGroup;
use pocketmine\YmlServerProperties;
use function array_keys;
use function array_pop;
use function array_reverse;
use function count;
use function hrtime;
use function in_array;
use function ini_get;
use function intdiv;
use function is_string;
use function max;
use function memory_get_usage;
use function microtime;
use function min;
use function preg_match;
use function round;
use function strtolower;
use function strtoupper;
use function trim;

/**
 * Keeps players who move fast over new terrain (elytra with rockets ~33 blocks/s, boats on ice 40-72 blocks/s) from
 * running the main thread out of memory.
 *
 * Upstream unloads a chunk only 30 seconds after the last player left it (World::unloadChunks()). A player crossing
 * new terrain at elytra speed leaves hundreds of chunks per second behind, so tens of thousands of unused chunks pile
 * up and `memory.main-hard-limit` is reached; upstream's own low-memory handling (MemoryManager) only queues more
 * unloads, which wait the same 30 seconds.
 *
 * When the memory PHP is really using reaches START_FRACTION of the hard limit (and `memory.chunk-memory-guard.enabled`
 * in pocketmine.yml is on, the default), this unloads chunks that have had no chunk loader for a grace time instead of 30
 * seconds. The grace time shrinks with the pressure (graceSeconds()): 10 seconds at START_FRACTION, down to 1 second as
 * the memory PHP has allocated nears EMERGENCY_ALLOCATED_FRACTION of the limit. Oldest first and taking turns between
 * worlds, every tick within a budget (UNLOADS_PER_TICK chunks and a time that grows with the pressure, much more when
 * the allocated memory nears the limit), and it stops below STOP_FRACTION.
 *
 * Unloading alone is not enough for many fast players: new chunks can be generated faster than old ones can be saved.
 * So from BRAKE_START_FRACTION on, World works on one chunk population at a time (populationLimit()) until the memory
 * is below BRAKE_STOP_FRACTION again: new terrain appears later instead of the server running out of memory. Generators
 * that work on the main thread (flat and void worlds) finish at once and are not slowed down.
 *
 * Unloads go through World::unloadChunk(), so chunks are saved and ChunkUnloadEvent is fired as usual (an exception
 * from saving or from a plugin propagates exactly as it does from upstream's own unloads); a chunk whose unload a
 * plugin cancels is left alone for REFUSED_RETRY_TICKS. Never touched: chunks with a chunk loader (players,
 * population in progress, plugins that registered one), spawn chunks, locked chunks, and chunks with unsaved block or
 * biome changes in a world whose autosave is off (upstream discards those on unload too, but only after 30 s; entity
 * and tile changes do not mark a chunk dirty, so they are not covered). Below the threshold, and with the setting off,
 * nothing changes.
 *
 * Plugins: as upstream, a chunk a plugin reads or edits over several ticks must be held with a ChunkLoader
 * (World::registerChunkLoader()) or World::lockChunk(); without one, World::getBlockAt() returns air and getChunk()
 * null once the chunk was unloaded. Upstream's 30 seconds hid a missing loader; under memory pressure this does not.
 */
final class ChunkMemoryGuard{
	/**
	 * The guard starts when the memory in use reaches this part of memory.main-hard-limit, and stops below the lower one
	 * (the gap avoids switching on and off every second).
	 */
	public const START_FRACTION = 0.55;
	public const STOP_FRACTION = 0.50;
	/**
	 * The same for the brake on new terrain (populationLimit()). It is above what the unloads settle at when they can
	 * keep up, so it only acts when they cannot.
	 */
	public const BRAKE_START_FRACTION = 0.65;
	public const BRAKE_STOP_FRACTION = 0.60;
	/**
	 * World goes on with its queue only when a population ends. With 32 places that hardly ever matters; with one, a plugin
	 * could stop the queue for good (it discards the chunk that is being populated, or locks a chunk next to the one that
	 * is waiting) or keep the place for itself (it orders one chunk after the other). So once the brake has been used,
	 * every world goes on with its queue every SCAN_EVERY_TICKS as well, with this many places while the brake is on.
	 */
	public const BRAKE_PLACES_PER_SCAN = 8;
	/** At most this many unloads per tick (the same number World::unloadChunks() allows)... */
	public const UNLOADS_PER_TICK = 96;
	/**
	 * ...and at most this much time per tick. Every unload also saves the chunk (about 1 ms for a freshly generated one),
	 * so the time allowed grows with the pressure: MIN_MS_PER_TICK at START_FRACTION, MAX_MS_PER_TICK from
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
	 * How long a chunk must have had no chunk loader before the guard unloads it: MAX_GRACE_SECONDS while the memory is
	 * at START_FRACTION, shrinking linearly to MIN_GRACE_SECONDS as the allocated memory reaches
	 * EMERGENCY_ALLOCATED_FRACTION of the limit (see graceSeconds()). Counted in server ticks (20 per second), so a plugin
	 * that works on a chunk over a number of ticks gets the same margin when the server is lagging.
	 */
	public const MAX_GRACE_SECONDS = 10.0;
	public const MIN_GRACE_SECONDS = 1.0;
	public const TICKS_PER_SECOND = 20;
	/**
	 * Looking for unused chunks walks every loaded chunk, so it is done at most once per second; how long each chunk has
	 * been unused is known to within this interval.
	 */
	public const SCAN_EVERY_TICKS = 20;
	/** A chunk whose unload was cancelled (ChunkUnloadEvent) is not tried again for this long (30 s). */
	public const REFUSED_RETRY_TICKS = 600;
	/**
	 * Logging: one WARNING per episode, when chunks are first unloaded early; an episode starts when the guard becomes
	 * active after having been inactive for at least WARN_EVERY_SECONDS (memory hovering around the thresholds goes in
	 * and out every few seconds: that is the same episode). While it lasts, a NOTICE at most every REMIND_EVERY_SECONDS,
	 * and only if chunks were unloaded since the previous message.
	 */
	public const WARN_EVERY_SECONDS = 600;
	public const REMIND_EVERY_SECONDS = 3600;

	public const RESULT_UNLOADED = 1;
	public const RESULT_REFUSED = 2;
	public const RESULT_SKIPPED = 3;

	/** memory.chunk-memory-guard.enabled, read on the first tick */
	private static ?bool $enabled = null;
	private static ?ChunkMemoryGuardWorlds $worlds = null;
	private static bool $active = false;
	private static bool $braking = false;
	/** the brake was used since the start: requests may be waiting in the queue of a world */
	private static bool $brakeUsed = false;
	private static bool $continuingQueues = false;
	private static int $ticks = 0;
	private static int $lastScan = -self::SCAN_EVERY_TICKS;
	/**
	 * world id => hashes of chunks to unload, the next one at the end (array_pop)
	 * @var int[][]
	 * @phpstan-var array<int, list<int>>
	 */
	private static array $queues = [];
	/**
	 * world id => chunk hash => tick of the first scan (of the ones in a row) that found it unused
	 * @var int[][]
	 * @phpstan-var array<int, array<int, int>>
	 */
	private static array $unusedSince = [];
	/**
	 * world id => chunk hash => tick from which it may be tried again
	 * @var int[][]
	 * @phpstan-var array<int, array<int, int>>
	 */
	private static array $refusedUntil = [];
	private static bool $episodeLogged = false;
	/** when the guard was last active (an activation more than WARN_EVERY_SECONDS later starts a new episode) */
	private static float $lastActive = -self::WARN_EVERY_SECONDS;
	private static float $lastMessage = -self::REMIND_EVERY_SECONDS;
	private static bool $limitProblemLogged = false;
	private static int $unloaded = 0;
	private static int $unloadedSinceMessage = 0;
	private static int $refused = 0;
	private static int $unloadNs = 0;
	private static int $scanNs = 0;
	private static ?string $cachedIni = null;
	private static int $cachedLimit = 0;

	private function __construct(){
		//NOOP
	}

	/**
	 * Hook for FenixHooks::onTick(). While memory is fine this only reads PHP's memory counters; with the setting off it
	 * does nothing at all.
	 */
	public static function tick(Server $server) : void{
		self::$enabled ??= self::readEnabled($server->getConfigGroup(), $server->getLogger());
		if(!self::$enabled || !$server->isRunning()){
			return;
		}
		$limit = self::memoryLimitBytes();
		if($limit === 0 && !self::$limitProblemLogged){
			self::$limitProblemLogged = true;
			$ini = ini_get("memory_limit");
			if(!self::isUnlimited($ini)){
				$server->getLogger()->warning(self::language($server)->get("pocketmine.fenix.world.memoryGuardNoLimit", ["value" => is_string($ini) ? $ini : "?"]));
			}
		}
		self::step(
			$limit,
			memory_get_usage(false),
			memory_get_usage(true),
			microtime(true),
			self::$worlds ??= new ChunkMemoryGuardWorldManager($server->getWorldManager()),
			$server->getLogger(),
			static fn(string $key, array $params) : string => self::language($server)->get($key, $params)
		);
	}

	private static function language(Server $server) : FenixLanguage{
		return new FenixLanguage($server->getLanguage()->getLang());
	}

	/**
	 * The body of tick(), with everything it reads from the server passed in.
	 *
	 * @internal tick() is the entry point; this is public so tests can drive the guard without a Server
	 * @phpstan-param \Closure(string, array<string, string>) : string $translate
	 */
	public static function step(int $limit, int $used, int $allocated, float $now, ChunkMemoryGuardWorlds $worlds, \Logger $logger, \Closure $translate) : void{
		++self::$ticks;
		self::$braking = self::shouldBrake(self::$braking, $used, $limit);
		self::$brakeUsed = self::$brakeUsed || self::$braking;
		if(self::$brakeUsed && self::$ticks % self::SCAN_EVERY_TICKS === 0){
			self::continueQueues($worlds);
		}
		$active = self::shouldBeActive(self::$active, $used, $limit);
		if($active !== self::$active){
			self::$active = $active;
			self::$queues = [];
			self::$unusedSince = [];
			if($active && $now - self::$lastActive >= self::WARN_EVERY_SECONDS){
				self::$episodeLogged = false; // memory was fine for a while: a new episode, worth a new warning
			}
			if(!$active){
				self::$refusedUntil = [];
				$logger->debug("Chunk memory guard: main-thread memory back below the stop threshold (" . intdiv($used, 1048576) . " MB), " . self::$unloaded . " chunks unloaded early so far");
			}
		}
		if(!self::$active){
			return;
		}
		self::$lastActive = $now;

		if(count(self::$queues) === 0){
			if(self::$ticks - self::$lastScan < self::SCAN_EVERY_TICKS){
				return;
			}
			self::$lastScan = self::$ticks;
			$scanStart = hrtime(true);
			self::$queues = self::scan($worlds, self::graceTicks($used, $limit, $allocated));
			self::$scanNs += hrtime(true) - $scanStart;
		}

		$start = hrtime(true);
		$deadline = $start + (int) (self::budgetMilliseconds($used, $limit, $allocated) * 1e6);
		$result = self::unloadFromQueues(
			self::$queues,
			static fn(int $worldId, int $hash) : int => $worlds->unload($worldId, $hash),
			self::UNLOADS_PER_TICK,
			static fn() : bool => hrtime(true) < $deadline
		);
		foreach($result["refused"] as [$worldId, $hash]){
			self::$refusedUntil[$worldId][$hash] = self::$ticks + self::REFUSED_RETRY_TICKS;
		}
		self::$unloaded += $result["unloaded"];
		self::$unloadedSinceMessage += $result["unloaded"];
		self::$refused += count($result["refused"]);
		self::$unloadNs += hrtime(true) - $start;

		self::maybeLog($logger, $translate, $now, $used, $limit);
	}

	/**
	 * How many chunk populations a world may work on at once: what chunk-generation.population-queue-size says, or one
	 * while the brake is on (see BRAKE_PLACES_PER_SCAN for the exception).
	 *
	 * @param int $waiting for a new request, how many are already waiting: while the brake is on they go first
	 */
	public static function populationLimit(int $configured, int $waiting = 0) : int{
		if(!self::$braking){
			return $configured;
		}
		if(self::$continuingQueues){
			return min(self::BRAKE_PLACES_PER_SCAN, $configured);
		}
		return $waiting > 0 ? 0 : min(1, $configured);
	}

	private static function continueQueues(ChunkMemoryGuardWorlds $worlds) : void{
		self::$continuingQueues = true;
		try{
			$worlds->continuePopulation();
		}finally{
			self::$continuingQueues = false;
		}
	}

	/**
	 * Reads the setting; values from the command line (--memory.chunk-memory-guard.enabled=false) are strings. On when the
	 * value is not understood, with a warning.
	 */
	public static function readEnabled(ServerConfigGroup $config, \Logger $logger) : bool{
		$value = $config->getProperty(YmlServerProperties::MEMORY_CHUNK_MEMORY_GUARD_ENABLED, true);
		if(is_string($value)){
			$value = strtolower(trim($value));
		}
		if(in_array($value, [false, 0, "0", "false", "off", "no"], true)){
			return false;
		}
		if(!in_array($value, [true, 1, "1", "true", "on", "yes"], true)){
			$logger->warning("pocketmine.yml: invalid value for " . YmlServerProperties::MEMORY_CHUNK_MEMORY_GUARD_ENABLED . " (use true or false); the guard stays on");
		}
		return true;
	}

	/**
	 * @phpstan-param \Closure(string, array<string, string>) : string $translate
	 */
	private static function maybeLog(\Logger $logger, \Closure $translate, float $now, int $used, int $limit) : void{
		if(self::$unloadedSinceMessage === 0 && (self::$episodeLogged || !self::$braking)){
			return; // nothing unloaded early since the last message (memory outside chunks is high) and no new brake: nothing to say
		}
		$params = [
			"used" => (string) intdiv($used, 1048576),
			"limit" => (string) intdiv($limit, 1048576),
			"unloaded" => (string) self::$unloadedSinceMessage,
			"minutes" => (string) (int) round(($now - self::$lastMessage) / 60),
		];
		if(!self::$episodeLogged){
			self::$episodeLogged = true;
			$logger->warning($translate("pocketmine.fenix.world.memoryGuard", $params));
		}elseif($now - self::$lastMessage >= self::REMIND_EVERY_SECONDS){
			$logger->notice($translate("pocketmine.fenix.world.memoryGuardStill", $params));
		}else{
			return;
		}
		self::$lastMessage = $now;
		self::$unloadedSinceMessage = 0;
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

	/**
	 * @return int[][] world id => chunk hashes to unload, the next one at the end
	 * @phpstan-return array<int, list<int>>
	 */
	private static function scan(ChunkMemoryGuardWorlds $worlds, int $graceTicks) : array{
		$refused = [];
		foreach(self::$refusedUntil as $worldId => $chunks){
			foreach($chunks as $hash => $until){
				if($until > self::$ticks){
					$refused[$worldId][$hash] = $until; // drop the expired ones
				}
			}
		}
		$unusedByWorld = $worlds->findUnloadable($refused);
		$kept = [];
		foreach($unusedByWorld as $worldId => $_){
			if(isset($refused[$worldId])){
				$kept[$worldId] = $refused[$worldId];
			}
		}
		self::$refusedUntil = $kept; // also forgets worlds that were unloaded
		[$queues, self::$unusedSince] = self::selectCandidates($unusedByWorld, self::$unusedSince, self::$ticks, $graceTicks);
		return $queues;
	}

	/**
	 * Candidates are the chunks every scan since at least $graceTicks ago found unused (a chunk that was in use at one
	 * scan starts over). Within a world the order is the order the chunks were loaded in, oldest first. The first scan
	 * after switching on never selects anything.
	 *
	 * @param int[][] $unusedByWorld world id => unused chunk hashes in load order
	 * @param int[][] $unusedSince   world id => chunk hash => tick, from the previous scan
	 * @phpstan-param array<int, list<int>>        $unusedByWorld
	 * @phpstan-param array<int, array<int, int>>  $unusedSince
	 *
	 * @return array{0: int[][], 1: int[][]} the queues (world id => hashes, next one at the end) and the new $unusedSince
	 * @phpstan-return array{0: array<int, list<int>>, 1: array<int, array<int, int>>}
	 */
	public static function selectCandidates(array $unusedByWorld, array $unusedSince, int $now, int $graceTicks) : array{
		$queues = [];
		$seen = [];
		foreach($unusedByWorld as $worldId => $hashes){
			$queue = [];
			$seen[$worldId] = [];
			foreach($hashes as $hash){
				$since = $unusedSince[$worldId][$hash] ?? $now;
				$seen[$worldId][$hash] = $since;
				if($since < $now && $now - $since >= $graceTicks){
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
	 * Time allowed for unloading in one tick: grows with the memory in use from START_FRACTION on, and jumps to
	 * EMERGENCY_MS_PER_TICK when the memory PHP has allocated nears the limit.
	 */
	public static function budgetMilliseconds(int $usedBytes, int $limitBytes, int $allocatedBytes = 0) : float{
		if($limitBytes <= 0){
			return 0.0;
		}
		if($allocatedBytes >= $limitBytes * self::EMERGENCY_ALLOCATED_FRACTION){
			return self::EMERGENCY_MS_PER_TICK;
		}
		$pressure = ($usedBytes / $limitBytes - self::START_FRACTION) / self::FULL_PRESSURE_SPAN;
		$pressure = max(0.0, min(1.0, $pressure));
		return self::MIN_MS_PER_TICK + (self::MAX_MS_PER_TICK - self::MIN_MS_PER_TICK) * $pressure;
	}

	/**
	 * How long a chunk must have been unused before the guard unloads it: MAX_GRACE_SECONDS when the memory (the larger of
	 * used and allocated; allocated is never smaller in practice) is at or below START_FRACTION of the limit, falling in a
	 * straight line to MIN_GRACE_SECONDS at EMERGENCY_ALLOCATED_FRACTION, and MIN_GRACE_SECONDS above it.
	 */
	public static function graceSeconds(int $usedBytes, int $limitBytes, int $allocatedBytes = 0) : float{
		if($limitBytes <= 0){
			return self::MAX_GRACE_SECONDS;
		}
		$fraction = max($usedBytes, $allocatedBytes) / $limitBytes;
		$span = self::EMERGENCY_ALLOCATED_FRACTION - self::START_FRACTION;
		$pressure = max(0.0, min(1.0, ($fraction - self::START_FRACTION) / $span));
		return self::MAX_GRACE_SECONDS - (self::MAX_GRACE_SECONDS - self::MIN_GRACE_SECONDS) * $pressure;
	}

	/** graceSeconds() in server ticks, at least one scan interval. */
	public static function graceTicks(int $usedBytes, int $limitBytes, int $allocatedBytes = 0) : int{
		return max(self::SCAN_EVERY_TICKS, (int) round(self::graceSeconds($usedBytes, $limitBytes, $allocatedBytes) * self::TICKS_PER_SECOND));
	}

	/**
	 * Starts at the start fraction of the limit, stops below the stop fraction (the gap avoids switching on and off
	 * every second). Never active without a limit.
	 */
	public static function shouldBeActive(bool $active, int $usedBytes, int $limitBytes) : bool{
		if($limitBytes <= 0){
			return false;
		}
		return $usedBytes >= $limitBytes * ($active ? self::STOP_FRACTION : self::START_FRACTION);
	}

	/**
	 * As shouldBeActive(), for the brake on new terrain.
	 */
	public static function shouldBrake(bool $braking, int $usedBytes, int $limitBytes) : bool{
		if($limitBytes <= 0){
			return false;
		}
		return $usedBytes >= $limitBytes * ($braking ? self::BRAKE_STOP_FRACTION : self::BRAKE_START_FRACTION);
	}

	/**
	 * The PHP memory limit of the main thread in bytes (PocketMine sets it from memory.main-hard-limit as "<n>M", or -1
	 * for no limit); 0 when unlimited or not understood. tick() logs once when a limit is set but not understood.
	 */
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

	/** Whether a memory_limit value means "no limit" (-1, what PocketMine sets for memory.main-hard-limit: 0). */
	public static function isUnlimited(string|false $iniValue) : bool{
		return $iniValue !== false && trim($iniValue) === "-1";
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
	public static function reset() : void{
		self::$enabled = null;
		self::$worlds = null;
		self::$active = false;
		self::$braking = false;
		self::$brakeUsed = false;
		self::$continuingQueues = false;
		self::$ticks = 0;
		self::$lastScan = -self::SCAN_EVERY_TICKS;
		self::$queues = [];
		self::$unusedSince = [];
		self::$refusedUntil = [];
		self::$episodeLogged = false;
		self::$lastActive = -self::WARN_EVERY_SECONDS;
		self::$lastMessage = -self::REMIND_EVERY_SECONDS;
		self::$limitProblemLogged = false;
		self::$unloaded = 0;
		self::$unloadedSinceMessage = 0;
		self::$refused = 0;
		self::$unloadNs = 0;
		self::$scanNs = 0;
	}
}
