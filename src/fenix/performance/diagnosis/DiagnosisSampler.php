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

namespace pocketmine\fenix\performance\diagnosis;

use pocketmine\entity\object\ItemEntity;
use pocketmine\fenix\performance\PerformanceProfiles;
use pocketmine\fenix\performance\ProfileOverlay;
use pocketmine\network\NetworkInterface;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\ServerProperties;
use pocketmine\timings\TimingsHandler;
use pocketmine\utils\Process;
use pocketmine\utils\Utils;
use pocketmine\YmlServerProperties as Yml;
use function array_sum;
use function count;
use function hrtime;
use function max;
use function memory_get_usage;
use function min;

/**
 * Samples the running server for a few seconds and then builds a DiagnosisReport.
 *
 * It reuses the built-in timings (switching them on only for the sample, unless the owner already had them on) and
 * gets its once-per-tick callback by registering itself as a network interface, the only per-tick hook core offers
 * without touching upstream code. When no check is running nothing is registered, so the cost is zero.
 */
final class DiagnosisSampler implements NetworkInterface{
	public const MIN_SECONDS = 5;
	public const MAX_SECONDS = 300;
	public const DEFAULT_SECONDS = 30;

	private static ?self $running = null;

	/** @var float[] */
	private array $tickMs = [];
	private int $lastTickNs = 0;
	private int $startNs;
	private float $queuedSum = 0.0;
	private bool $enabledTimings;
	/** @var array<int, array{total: float, count: int}> */
	private array $baseline = [];
	private int $targetTicks;

	/**
	 * @phpstan-param \Closure(DiagnosisReport) : void $onDone
	 */
	private function __construct(
		private Server $server,
		int $seconds,
		private \Closure $onDone
	){
		$this->targetTicks = $seconds * Server::TARGET_TICKS_PER_SECOND;
		$this->enabledTimings = !TimingsHandler::isEnabled();
		if($this->enabledTimings){
			TimingsHandler::setEnabled();
		}else{
			foreach(TimingsBreakdown::captureRecords() as $id => $record){
				$this->baseline[$id] = ["total" => $record["total"], "count" => $record["count"]];
			}
		}
		$this->startNs = hrtime(true);
	}

	public static function isRunning() : bool{
		return self::$running !== null;
	}

	/**
	 * Starts a check. Returns false if one is already running.
	 *
	 * @phpstan-param \Closure(DiagnosisReport) : void $onDone called on the main thread when the sample is complete
	 */
	public static function begin(Server $server, int $seconds, \Closure $onDone) : bool{
		if(self::$running !== null){
			return false;
		}
		$sampler = new self($server, max(self::MIN_SECONDS, min(self::MAX_SECONDS, $seconds)), $onDone);
		if(!$server->getNetwork()->registerInterface($sampler)){
			$sampler->restoreTimings();
			return false;
		}
		self::$running = $sampler;
		return true;
	}

	public function start() : void{
		//NOOP: nothing to open
	}

	public function setName(string $name) : void{
		//NOOP: not a real network interface
	}

	public function shutdown() : void{
		if(self::$running === $this){
			self::$running = null;
			$this->restoreTimings();
		}
	}

	public function tick() : void{
		$now = hrtime(true);
		if($this->lastTickNs !== 0){
			// getTickUsage() is the previous tick's work as a share of 50 ms, capped at 100 %; when the server is
			// overloaded, the time between two ticks is the real tick length.
			$usage = $this->server->getTickUsage();
			$this->tickMs[] = $usage < 100 ? $usage / 100 * DiagnosisReport::TICK_BUDGET_MS : ($now - $this->lastTickNs) / 1e6;
		}
		$this->lastTickNs = $now;
		$this->queuedSum += array_sum($this->server->getAsyncPool()->getTaskQueueSizes());

		if(count($this->tickMs) >= $this->targetTicks){
			$this->finish($now);
		}
	}

	private function restoreTimings() : void{
		if($this->enabledTimings){
			TimingsHandler::setEnabled(false);
			$this->enabledTimings = false;
		}
	}

	private function finish(int $now) : void{
		$report = $this->buildReport(($now - $this->startNs) / 1e9);
		self::$running = null;
		$this->restoreTimings();
		$this->server->getNetwork()->unregisterInterface($this);
		($this->onDone)($report);
	}

	private function buildReport(float $seconds) : DiagnosisReport{
		$server = $this->server;
		$cfg = $server->getConfigGroup();
		$breakdown = new TimingsBreakdown(TimingsBreakdown::captureRecords(), $this->baseline);

		$worlds = [];
		foreach($server->getWorldManager()->getWorlds() as $world){
			$items = 0;
			$types = [];
			$entities = 0;
			foreach($world->getEntities() as $entity){
				if($entity instanceof Player){
					continue;
				}
				$entities++;
				if($entity instanceof ItemEntity){
					$items++;
				}
				$type = (new \ReflectionClass($entity))->getShortName();
				$types[$type] = ($types[$type] ?? 0) + 1;
			}
			$worlds[] = [
				"name" => $world->getFolderName(),
				"chunks" => count($world->getLoadedChunks()),
				"ticking" => count($world->getTickingChunks()),
				"entities" => $entities,
				"items" => $items,
				"players" => count($world->getPlayers()),
				"types" => $types,
			];
		}

		$workers = $server->getAsyncPool()->getSize();
		$process = Utils::getOS() === Utils::OS_LINUX ? Process::getAdvancedMemoryUsage()[1] / 1048576 : null;
		$memory = [
			"main" => memory_get_usage(true) / 1048576,
			"limit" => (float) $cfg->getPropertyInt(Yml::MEMORY_MAIN_HARD_LIMIT, 0),
			"process" => $process,
			"workers" => $workers,
			"queued" => count($this->tickMs) > 0 ? $this->queuedSum / (count($this->tickMs) + 1) : 0.0,
		];

		$settings = [
			"view-distance" => $server->getViewDistance(),
			"chunk-ticking.tick-radius" => $cfg->getPropertyInt(Yml::CHUNK_TICKING_TICK_RADIUS, 4),
			"chunk-ticking.blocks-per-subchunk-per-tick" => $cfg->getPropertyInt(Yml::CHUNK_TICKING_BLOCKS_PER_SUBCHUNK_PER_TICK, 3),
			"chunk-sending.per-tick" => $cfg->getPropertyInt(Yml::CHUNK_SENDING_PER_TICK, 4),
			"chunk-generation.population-queue-size" => $cfg->getPropertyInt(Yml::CHUNK_GENERATION_POPULATION_QUEUE_SIZE, 2),
			"ticks-per.autosave" => $cfg->getPropertyInt(Yml::TICKS_PER_AUTOSAVE, 6000),
			"settings.async-workers" => $workers,
			"network.async-compression" => $cfg->getPropertyBool(Yml::NETWORK_ASYNC_COMPRESSION, true),
			"network.compression-level" => $cfg->getPropertyInt(Yml::NETWORK_COMPRESSION_LEVEL, 6),
			"memory.main-hard-limit" => $cfg->getPropertyInt(Yml::MEMORY_MAIN_HARD_LIMIT, 0),
		];

		$profile = ProfileOverlay::getActive()?->getProfile()?->getName();
		$recommended = PerformanceProfiles::recommend(
			$server->getGamemode(),
			$cfg->getConfigInt(ServerProperties::MAX_PLAYERS, Server::DEFAULT_MAX_PLAYERS),
			null,
			Utils::getCoreCount()
		);

		$ticks = $this->tickMs;
		return new DiagnosisReport($breakdown, $ticks, $seconds, $worlds, $memory, $settings, $profile, $recommended, !$this->enabledTimings && count($this->baseline) > 0);
	}
}
