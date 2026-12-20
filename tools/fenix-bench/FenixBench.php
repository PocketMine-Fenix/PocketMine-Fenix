<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace fenix\bench;

use pocketmine\entity\Location;
use pocketmine\entity\Zombie;
use pocketmine\event\Listener;
use pocketmine\event\world\ChunkLoadEvent;
use pocketmine\event\world\ChunkPopulateEvent;
use pocketmine\event\world\WorldSaveEvent;
use pocketmine\fenix\performance\diagnosis\TimingsBreakdown;
use pocketmine\fenix\performance\ProfileOverlay;
use pocketmine\fenix\world\ChunkMemoryGuard;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\cache\ChunkCache;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\player\ChunkSelector;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\ChunkLoader;
use pocketmine\world\ChunkTicker;
use pocketmine\world\World;
use function array_map;
use function array_slice;
use function array_sum;
use function ceil;
use function class_exists;
use function cos;
use function count;
use function file_get_contents;
use function file_put_contents;
use function floor;
use function function_exists;
use function gc_collect_cycles;
use function getmypid;
use function getrusage;
use function hrtime;
use function implode;
use function intdiv;
use function is_array;
use function is_countable;
use function is_file;
use function is_float;
use function is_numeric;
use function is_scalar;
use function is_string;
use function json_encode;
use function ksort;
use function libdeflate_deflate_compress;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function microtime;
use function min;
use function mt_getrandmax;
use function mt_rand;
use function preg_match;
use function round;
use function rsort;
use function shell_exec;
use function sin;
use function sort;
use function strlen;
use function trim;
use function zlib_encode;
use const FILE_APPEND;
use const JSON_PRETTY_PRINT;
use const M_PI;
use const PHP_INT_MIN;
use const PHP_OS_FAMILY;
use const ZLIB_ENCODING_RAW;

/**
 * PocketMine-Fenix benchmark plugin (script plugin, loaded by tools/fenix-bench/run.php).
 *
 * Simulates players without a real Minecraft client: every simulated player owns a chunk loader and a chunk ticker
 * exactly like a real Player does, requests chunks at `chunk-sending.per-tick` per tick in the same spiral order,
 * encodes them through the real ChunkCache (serialisation + compression on the async pool, once per protocol),
 * and walks through the world so new terrain is loaded and generated. Optional mobs and item entities add entity load.
 *
 * Movement (--fenixbench.movement): "wall" (default) moves the players by `speed` x 20 blocks per second of real time,
 * so a server that falls behind (TPS below 20) sees them move as fast as real players would, and the warm-up and
 * measurement last `warmup` / `measure` seconds of real time. "tick" is the old mode: `speed` blocks per tick and
 * durations in ticks, so players slow down together with the server. Results report the speed really achieved.
 *
 * All knobs are read from the command line as --fenixbench.<name>=<value> (see run.php). Results are written as JSON.
 *
 * @name FenixBench
 * @main fenix\bench\Main
 * @version 1.0.0
 * @api 5.0.0
 */
class Main extends PluginBase implements Listener{
	/** File run.php puts in every server folder it creates. */
	public const MARKER = "fenix-bench.marker";

	/** @var SimPlayer[] */
	private array $players = [];
	/** @var TypeConverter[] */
	private array $converters = [];

	private int $tick = 0;
	private int $warmupTicks;
	private int $measureTicks;
	/** @var float[] */
	private array $tickMs = [];
	private int $lastHr = 0;
	private float $cpuStart = 0.0;
	private int $wallStart = 0;
	private int $chunksLoaded = 0;
	private int $chunksPopulated = 0;
	private int $chunksEncoded = 0;
	private bool $measuring = false;
	private float $entityMotion;
	/** true: players move by real time (blocks per second), false: by ticks (blocks per tick) */
	private bool $wallMovement = true;
	/** blocks per tick at 20 TPS */
	private float $speed = 0.0;
	private int $firstTickHr = 0;
	private int $lastMoveHr = 0;
	/** blocks every player moved since the start, and during the measurement */
	private float $distance = 0.0;
	private float $distanceMeasured = 0.0;
	/** hrtime of the last WorldSaveEvent (autosave), until the next tick measures how long the save took */
	private ?int $saveStartedAt = null;
	/** milliseconds from WorldSaveEvent to the start of the next tick (the save and the rest of that tick), this second */
	private float $saveMsThisSecond = 0.0;
	private int $saves = 0;
	private float $saveMsMax = 0.0;

	private function opt(string $name, string $default) : string{
		$value = $this->getServer()->getConfigGroup()->getProperty("fenixbench.$name", $default);
		return is_scalar($value) ? (string) $value : $default;
	}

	protected function onEnable() : void{
		$server = $this->getServer();
		// This plugin stops world time, walks fake players through the world, generates terrain and shuts the server
		// down: it only runs in a server folder that tools/fenix-bench/run.php created for it.
		if(!is_file($server->getDataPath() . self::MARKER) || $this->opt("out", "") === ""){
			$this->getLogger()->warning("FenixBench is a benchmark tool for tools/fenix-bench/run.php and does nothing on a normal server. Remove it from the plugins folder.");
			$server->getPluginManager()->disablePlugin($this);
			return;
		}
		$world = $server->getWorldManager()->getDefaultWorld() ?? throw new \RuntimeException("no default world");
		$world->setTime(6000);
		$world->stopTime();

		$this->warmupTicks = (int) ((float) $this->opt("warmup", "20") * 20);
		$this->measureTicks = (int) ((float) $this->opt("measure", "60") * 20);
		$playerCount = (int) $this->opt("players", "10");
		$spread = (float) $this->opt("spread", "160");
		$speed = (float) $this->opt("speed", "0.2158"); // blocks per tick at 20 TPS; 0.2158 = walking (4.3 blocks/s)
		$this->speed = $speed;
		$movement = $this->opt("movement", "wall");
		if($movement !== "wall" && $movement !== "tick"){
			throw new \RuntimeException("--fenixbench.movement must be wall or tick");
		}
		$this->wallMovement = $movement === "wall";
		$clientRadius = (int) $this->opt("client-radius", "16");
		$entities = (int) $this->opt("entities", "0");
		$items = (int) $this->opt("items", "0");
		$this->entityMotion = (float) $this->opt("entity-motion", "0.15");
		$protocols = max(1, (int) $this->opt("protocols", "1"));

		$accepted = ProtocolInfo::ACCEPTED_PROTOCOL;
		rsort($accepted);
		foreach(array_slice($accepted, 0, $protocols) as $protocolId){
			$this->converters[] = TypeConverter::getInstance($protocolId);
		}

		$viewRadius = $server->getAllowedViewDistance($clientRadius);
		$perTick = $server->getConfigGroup()->getPropertyInt("chunk-sending.per-tick", 4);
		$tickRadius = min($viewRadius, $world->getChunkTickRadius());
		$spawn = $world->getSpawnLocation();
		for($i = 0; $i < $playerCount; $i++){
			$angle = 2 * M_PI * $i / max(1, $playerCount);
			$r = $playerCount > 1 ? $spread : 0.0;
			$this->players[] = new SimPlayer(
				$world,
				$spawn->x + cos($angle) * $r,
				$spawn->z + sin($angle) * $r,
				cos($angle + 1.3) * $speed,
				sin($angle + 1.3) * $speed,
				$viewRadius,
				$tickRadius,
				$perTick,
				$this->converters,
				fn() => $this->measuring && ++$this->chunksEncoded > 0,
				(int) $this->opt("reverse-every", "0")
			);
		}

		$server->getPluginManager()->registerEvents($this, $this);
		$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(fn() => $this->onTick($entities, $items)), 1);
		$this->getLogger()->info("movement=$movement speed=" . round($speed * 20, 1) . " blocks/s players=$playerCount view=$viewRadius tick-radius=$tickRadius per-tick=$perTick protocols=" . count($this->converters) . " entities=$entities items=$items");
	}

	public function onChunkLoad(ChunkLoadEvent $event) : void{
		if($this->measuring){
			$this->chunksLoaded++;
		}
	}

	public function onWorldSave(WorldSaveEvent $event) : void{
		$this->saveStartedAt = hrtime(true);
	}

	public function onChunkPopulate(ChunkPopulateEvent $event) : void{
		if($this->measuring){
			$this->chunksPopulated++;
		}
	}

	private function spawnEntities(World $world, int $mobs, int $items) : void{
		$n = count($this->players);
		for($i = 0; $i < $mobs + $items; $i++){
			$p = $this->players[$i % $n];
			$x = $p->x + mt_rand(-24, 24) + 0.5;
			$z = $p->z + mt_rand(-24, 24) + 0.5;
			if(!$world->isChunkLoaded(((int) floor($x)) >> 4, ((int) floor($z)) >> 4)){
				continue;
			}
			$y = ($world->getHighestBlockAt((int) floor($x), (int) floor($z)) ?? 64) + 1;
			if($i < $mobs){
				$e = new Zombie(Location::fromObject(new Vector3($x, $y, $z), $world));
				$e->spawnToAll();
			}else{
				$world->dropItem(new Vector3($x, $y, $z), VanillaItems::STICK()->setCount(1 + ($i % 63)), null, 0);
			}
		}
	}

	private function onTick(int $mobs, int $items) : void{
		$now = hrtime(true);
		$server = $this->getServer();
		$this->tick++;
		if($this->saveStartedAt !== null){
			// the world saves in WorldManager::tick(), after the scheduler: this is the save plus the rest of that tick
			$ms = ($now - $this->saveStartedAt) / 1e6;
			$this->saveMsThisSecond += $ms;
			$this->saveMsMax = max($this->saveMsMax, $ms);
			$this->saves++;
			$this->saveStartedAt = null;
		}
		// "second" in the trace is ticks / 20; wall_s is real time since the first tick
		if($this->tick % 20 === 0 && $this->opt("trace", "0") === "1"){
			$this->trace($server->getDataPath() . "trace.csv");
		}
		if($this->tick % 20 === 0){
			$this->saveMsThisSecond = 0.0;
		}
		if($this->measuring){
			// getTickUsage() is the previous tick's work as a share of 50 ms (capped at 100 %); when the server is
			// overloaded the interval between ticks is the real tick length.
			$usage = $server->getTickUsage();
			$intervalMs = ($now - $this->lastHr) / 1e6;
			$this->tickMs[] = $usage < 100 ? $usage * 0.5 : $intervalMs;
		}
		$this->lastHr = $now;

		if($this->firstTickHr === 0){
			$this->firstTickHr = $now;
			$this->lastMoveHr = $now;
		}
		// steps of `speed` blocks to move this tick: one per tick, or one per 50 ms of real time since the last tick
		$steps = $this->wallMovement ? ($now - $this->lastMoveHr) / 50e6 : 1.0;
		$this->lastMoveHr = $now;
		$this->distance += $steps * $this->speed;
		if($this->measuring){
			$this->distanceMeasured += $steps * $this->speed;
		}
		foreach($this->players as $p){
			$p->tick($steps);
		}

		$world = $server->getWorldManager()->getDefaultWorld();
		if($world === null){
			return;
		}
		if($this->tick === (int) ($this->warmupTicks / 2) && ($mobs > 0 || $items > 0)){
			$this->spawnEntities($world, $mobs, $items);
		}
		if($this->entityMotion > 0 && $this->tick % 10 === 0){
			foreach($world->getEntities() as $e){
				if($e instanceof Zombie){
					$e->setMotion(new Vector3((mt_rand() / mt_getrandmax() - 0.5) * $this->entityMotion * 2, 0, (mt_rand() / mt_getrandmax() - 0.5) * $this->entityMotion * 2));
				}
			}
		}

		if($this->wallMovement){
			$startMeasuring = !$this->measuring && $this->wallStart === 0 && $now - $this->firstTickHr >= $this->warmupTicks * 50e6;
			$stopMeasuring = $this->measuring && $now - $this->wallStart >= $this->measureTicks * 50e6;
		}else{
			$startMeasuring = $this->tick === $this->warmupTicks;
			$stopMeasuring = $this->tick === $this->warmupTicks + $this->measureTicks;
		}
		if($startMeasuring){
			$this->measuring = true;
			$this->cpuStart = self::cpuSeconds();
			$this->wallStart = $now;
			gc_collect_cycles();
			if($this->opt("timings", "0") === "1" && class_exists(TimingsBreakdown::class)){
				TimingsHandler::setEnabled();
			}
		}elseif($stopMeasuring){
			$this->measuring = false;
			$this->finish($world, $now);
		}
	}

	/**
	 * Once per second: memory and the size of the World's internal chunk bookkeeping (read by reflection; this is a
	 * diagnostic tool, not plugin code), appended as a CSV line to $file.
	 */
	private function trace(string $file) : void{
		$world = $this->getServer()->getWorldManager()->getDefaultWorld();
		if($world === null){
			return;
		}
		$count = function(string $property) use ($world) : int{
			$p = new \ReflectionProperty(World::class, $property);
			$v = $p->getValue($world);
			return is_countable($v) ? count($v) : -1;
		};
		$unloadQueue = (new \ReflectionProperty(World::class, "unloadQueue"))->getValue($world);
		$now = microtime(true);
		$waitingToUnload = 0;
		if(is_array($unloadQueue)){
			foreach($unloadQueue as $time){
				if(is_float($time) && $time > $now - 30){
					$waitingToUnload++;
				}
			}
		}
		$populated = 0;
		foreach($world->getLoadedChunks() as $chunk){
			if($chunk->isPopulated()){
				$populated++;
			}
		}
		$withLoader = $count("chunkLoaders");
		$lastTicks = array_slice($this->tickMs, -20);
		$row = [
			round($this->tick / 20),
			round(memory_get_usage(true) / 1048576),
			round(memory_get_usage(false) / 1048576),
			count($world->getLoadedChunks()),
			$populated,
			$withLoader,
			$count("unloadQueue"),
			$waitingToUnload,
			$count("chunkPopulationRequestMap"),
			$count("chunkPopulationRequestQueue"),
			$count("activeChunkPopulationTasks"),
			$count("chunkLock"),
			array_sum($this->getServer()->getAsyncPool()->getTaskQueueSizes()),
			$this->chunksPopulated,
			class_exists(ChunkMemoryGuard::class) ? (ChunkMemoryGuard::isActive() ? 1 : 0) : -1,
			class_exists(ChunkMemoryGuard::class) ? ChunkMemoryGuard::getUnloadedCount() : -1,
			class_exists(ChunkMemoryGuard::class) ? round(ChunkMemoryGuard::getUnloadMilliseconds()) : -1,
			count($lastTicks) > 0 ? round(array_sum($lastTicks) / count($lastTicks), 2) : 0,
			count($lastTicks) > 0 ? round(max($lastTicks), 1) : 0,
			round($this->saveMsThisSecond, 1),
			round((hrtime(true) - $this->firstTickHr) / 1e9, 1),
			round($this->distance),
		];
		if(!is_file($file)){
			file_put_contents($file, "second,mem_mb,mem_used_mb,loaded_chunks,populated_chunks,chunks_with_loader,unload_queue,unload_waiting_30s,population_requests,population_queue,population_running,locked_chunks,async_queued,populated_total,guard_active,guard_unloaded,guard_unload_ms_total,tick_ms_mean_1s,tick_ms_max_1s,world_save_ms_1s,wall_s,blocks_moved\n");
		}
		file_put_contents($file, implode(",", $row) . "\n", FILE_APPEND);
	}

	private static function cpuSeconds() : float{
		$r = getrusage();
		if($r === false){
			return 0.0;
		}
		return $r["ru_utime.tv_sec"] + $r["ru_utime.tv_usec"] / 1e6 + $r["ru_stime.tv_sec"] + $r["ru_stime.tv_usec"] / 1e6;
	}

	private static function workingSetBytes() : ?int{
		if(PHP_OS_FAMILY === "Windows"){
			$out = @shell_exec("powershell -NoProfile -Command \"(Get-Process -Id " . getmypid() . ").WorkingSet64\"");
			return is_string($out) && is_numeric(trim($out)) ? (int) trim($out) : null;
		}
		$status = @file_get_contents("/proc/self/status");
		if(is_string($status) && preg_match('/VmRSS:\s+(\d+) kB/', $status, $m) === 1){
			return (int) $m[1] * 1024;
		}
		return null;
	}

	/**
	 * @param float[] $sorted
	 * @phpstan-param list<float> $sorted
	 */
	private static function percentile(array $sorted, float $p) : float{
		if(count($sorted) === 0){
			return 0.0;
		}
		$idx = (int) min(count($sorted) - 1, max(0, (int) ceil($p / 100 * count($sorted)) - 1));
		return $sorted[$idx];
	}

	/**
	 * Serializes up to 300 loaded chunks exactly like ChunkRequestTask (full LevelChunk payload) and compresses them
	 * with the same function ZlibCompressor uses, at several levels: real data, no network needed.
	 *
	 * @return array<int, array{ms_per_chunk: float, bytes_per_chunk: int, ratio: float}>
	 */
	private function compressionBench(World $world) : array{
		$converter = $this->converters[0];
		$payloads = [];
		foreach($world->getLoadedChunks() as $chunk){
			$payloads[] = ChunkSerializer::serializeFullChunk($chunk, 0, $converter, ChunkSerializer::serializeTiles($chunk, $converter));
			if(count($payloads) >= 300){
				break;
			}
		}
		$raw = array_sum(array_map(strlen(...), $payloads));
		$result = [];
		foreach([1, 4, 6, 7, 9] as $level){
			$bytes = 0;
			$start = hrtime(true);
			for($round = 0; $round < 3; $round++){
				$bytes = 0;
				foreach($payloads as $payload){
					$bytes += strlen(function_exists('libdeflate_deflate_compress') ? libdeflate_deflate_compress($payload, $level) : (string) zlib_encode($payload, ZLIB_ENCODING_RAW, $level));
				}
			}
			$ns = hrtime(true) - $start;
			$result[$level] = [
				"ms_per_chunk" => round($ns / 3 / max(1, count($payloads)) / 1e6, 4),
				"bytes_per_chunk" => intdiv($bytes, max(1, count($payloads))),
				"ratio" => round($bytes / max(1, $raw), 4),
			];
		}
		$result[0] = ["ms_per_chunk" => 0.0, "bytes_per_chunk" => intdiv($raw, max(1, count($payloads))), "ratio" => 1.0];
		ksort($result);
		return $result;
	}

	private function finish(World $world, int $now) : void{
		$wall = ($now - $this->wallStart) / 1e9;
		$cpu = self::cpuSeconds() - $this->cpuStart;
		$sorted = $this->tickMs;
		sort($sorted);
		$entityCount = count($world->getEntities());
		$result = [
			"ticks" => count($this->tickMs),
			"wall_s" => round($wall, 2),
			"tps" => round(count($this->tickMs) / max(0.001, $wall), 2),
			"movement" => $this->wallMovement ? "wall" : "tick",
			"speed_set_bps" => round($this->speed * 20, 2),
			// blocks per second of real time every player really moved during the measurement
			"speed_effective_bps" => round($this->distanceMeasured / max(0.001, $wall), 2),
			"mspt_mean" => round(array_sum($sorted) / max(1, count($sorted)), 3),
			"mspt_p50" => round(self::percentile($sorted, 50), 3),
			"mspt_p95" => round(self::percentile($sorted, 95), 3),
			"mspt_p99" => round(self::percentile($sorted, 99), 3),
			"mspt_max" => round(self::percentile($sorted, 100), 3),
			"cpu_pct" => round($cpu / max(0.001, $wall) * 100, 1),
			"mem_main_mb" => round(memory_get_usage(true) / 1048576, 1),
			"mem_main_peak_mb" => round(memory_get_peak_usage(true) / 1048576, 1),
			// memory PHP objects really use, without what the allocator keeps reserved
			"mem_main_used_mb" => round(memory_get_usage(false) / 1048576, 1),
			"rss_mb" => ($ws = self::workingSetBytes()) !== null ? round($ws / 1048576, 1) : null,
			"chunks_loaded_now" => count($world->getLoadedChunks()),
			"ticking_chunks" => count($world->getTickingChunks()),
			"chunk_loads" => $this->chunksLoaded,
			"chunk_generations" => $this->chunksPopulated,
			"chunk_encodes" => $this->chunksEncoded,
			"world_saves" => $this->saves,
			"world_save_ms_max" => round($this->saveMsMax, 1),
			"guard_unloaded" => class_exists(ChunkMemoryGuard::class) ? ChunkMemoryGuard::getUnloadedCount() : null,
			"guard_unload_ms" => class_exists(ChunkMemoryGuard::class) ? round(ChunkMemoryGuard::getUnloadMilliseconds()) : null,
			"guard_scan_ms" => class_exists(ChunkMemoryGuard::class) ? round(ChunkMemoryGuard::getScanMilliseconds()) : null,
			"entities" => $entityCount,
			"async_workers" => $this->getServer()->getAsyncPool()->getSize(),
			"profile" => class_exists(ProfileOverlay::class) ? ProfileOverlay::getActive()?->getProfile()?->getName() : null,
			"categories" => TimingsHandler::isEnabled() && class_exists(TimingsBreakdown::class) ?
				array_map(fn(float $ms) => round($ms, 3), (new TimingsBreakdown(TimingsBreakdown::captureRecords()))->getCategoryMsPerTick()) : null,
		];
		if($this->opt("compressbench", "0") === "1"){
			$result["compression"] = $this->compressionBench($world);
		}
		$out = $this->opt("out", "");
		$json = json_encode($result, JSON_PRETTY_PRINT);
		if($out !== ""){
			file_put_contents($out, $json);
		}
		$this->getLogger()->info("RESULT " . json_encode($result));
		$this->getServer()->shutdown();
	}
}

final class SimPlayer{
	private ChunkLoader $loader;
	private ChunkTicker $ticker;
	/** @var array<int, bool> hash => sent */
	private array $used = [];
	/** @var array<int, true> */
	private array $queue = [];
	/** @var array<int, true> */
	private array $ticking = [];
	private int $active = 0;
	private int $lastChunkX = PHP_INT_MIN;
	private int $lastChunkZ = PHP_INT_MIN;
	private ChunkSelector $selector;

	/**
	 * @param TypeConverter[] $converters
	 * @phpstan-param \Closure() : bool $onEncoded
	 */
	public function __construct(
		private World $world,
		public float $x,
		public float $z,
		private float $dx,
		private float $dz,
		private int $viewRadius,
		private int $tickRadius,
		private int $perTick,
		private array $converters,
		private \Closure $onEncoded,
		private int $reverseEvery = 0
	){
		$this->loader = new class implements ChunkLoader{};
		$this->ticker = new ChunkTicker();
		$this->selector = new ChunkSelector();
	}

	private float $steps = 0.0;

	/** @param float $steps how far to move, in units of the per-tick speed (1 = one tick at 20 TPS) */
	public function tick(float $steps = 1.0) : void{
		// --fenixbench.reverse-every=N: walk back and forth (turn around every N steps, i.e. N ticks at 20 TPS), so chunks
		// leave and re-enter the view area over and over
		$before = $this->steps;
		$this->steps += $steps;
		if($this->reverseEvery > 0 && floor($this->steps / $this->reverseEvery) > floor($before / $this->reverseEvery)){
			$this->dx = -$this->dx;
			$this->dz = -$this->dz;
		}
		$this->x += $this->dx * $steps;
		$this->z += $this->dz * $steps;
		$cx = ((int) floor($this->x)) >> 4;
		$cz = ((int) floor($this->z)) >> 4;
		if($cx !== $this->lastChunkX || $cz !== $this->lastChunkZ){
			$this->lastChunkX = $cx;
			$this->lastChunkZ = $cz;
			$this->reorder($cx, $cz);
		}
		$this->request();
	}

	private function reorder(int $cx, int $cz) : void{
		$wanted = [];
		$this->queue = [];
		foreach($this->selector->selectChunks($this->viewRadius, $cx, $cz) as $hash){
			$wanted[$hash] = true;
			if(!isset($this->used[$hash])){
				$this->queue[$hash] = true;
			}
		}
		$newTicking = [];
		foreach($this->selector->selectChunks($this->tickRadius, $cx, $cz) as $hash){
			$newTicking[$hash] = true;
		}
		foreach($this->used as $hash => $_){
			if(!isset($wanted[$hash])){
				World::getXZ($hash, $x, $z);
				$this->world->unregisterChunkLoader($this->loader, $x, $z);
				$this->world->unregisterTickingChunk($this->ticker, $x, $z);
				unset($this->used[$hash], $this->ticking[$hash]);
			}
		}
		foreach($this->ticking as $hash => $_){
			if(!isset($newTicking[$hash])){
				World::getXZ($hash, $x, $z);
				$this->world->unregisterTickingChunk($this->ticker, $x, $z);
				unset($this->ticking[$hash]);
			}
		}
		foreach($newTicking as $hash => $_){
			if(isset($this->used[$hash]) && !isset($this->ticking[$hash])){
				World::getXZ($hash, $x, $z);
				$this->world->registerTickingChunk($this->ticker, $x, $z);
				$this->ticking[$hash] = true;
			}
		}
		$this->wantedTicking = $newTicking;
	}

	/** @var array<int, true> */
	private array $wantedTicking = [];

	private function request() : void{
		$limit = $this->perTick - $this->active;
		$count = 0;
		foreach($this->queue as $hash => $_){
			if($count++ >= $limit){
				break;
			}
			unset($this->queue[$hash]);
			World::getXZ($hash, $x, $z);
			$this->used[$hash] = false;
			$this->active++;
			$this->world->registerChunkLoader($this->loader, $x, $z, true);
			if(isset($this->wantedTicking[$hash])){
				$this->world->registerTickingChunk($this->ticker, $x, $z);
				$this->ticking[$hash] = true;
			}
			$this->world->requestChunkPopulation($x, $z, $this->loader)->onCompletion(
				function() use ($hash, $x, $z) : void{
					$this->active--;
					if(!isset($this->used[$hash])){
						return;
					}
					$this->used[$hash] = true;
					$cache = ChunkCache::getInstance($this->world, ZlibCompressor::getInstance());
					foreach($this->converters as $converter){
						$cache->request($x, $z, $converter);
						($this->onEncoded)();
					}
				},
				function() use ($hash) : void{
					$this->active--;
					unset($this->used[$hash]);
				}
			);
		}
	}
}
