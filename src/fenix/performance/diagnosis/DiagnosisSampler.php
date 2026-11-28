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
use pocketmine\player\Player;
use pocketmine\Server;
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
 * It reuses the built-in timings: they are switched on for the sample and off again afterwards, unless they were
 * already on, in which case they are left alone and only the difference over the sample is counted. It is driven
 * once per tick by FenixHooks::onTick(); when no check is running that call returns immediately.
 */
final class DiagnosisSampler{
	public const MIN_SECONDS = 5;
	public const MAX_SECONDS = 300;
	public const DEFAULT_SECONDS = 30;

	public const NOTE_ALREADY_ON = "diag.timingsNote";
	public const NOTE_RESET = "diag.timingsReset";

	private static ?self $running = null;

	/**
	 * @var float[]
	 * @phpstan-var list<float>
	 */
	private array $tickMs = [];
	private int $lastTickNs = 0;
	private int $startNs = 0;
	private float $queuedSum = 0.0;
	private bool $enabledTimings = false;
	private bool $wasReset = false;
	private bool $aborted = false;
	/** @var array<int, array{total: float, count: int, peak: int}> */
	private array $baseline = [];
	private int $targetTicks;
	/** @phpstan-var (\Closure(bool) : void)|null */
	private ?\Closure $toggleCallback = null;
	/** @phpstan-var (\Closure() : void)|null */
	private ?\Closure $reloadCallback = null;

	/**
	 * @internal use begin(); public for tests
	 *
	 * @phpstan-param \Closure() : float $tickUsage percentage of the previous tick's 50 ms that was used (Server::getTickUsage())
	 * @phpstan-param \Closure() : int $queuedTasks async tasks waiting right now
	 * @phpstan-param \Closure(TimingsBreakdown, list<float>, float, float, list<string>) : DiagnosisReport $build
	 * @phpstan-param \Closure(DiagnosisReport) : void $onDone
	 * @phpstan-param \Closure(string) : void $onFailed message key or error text
	 */
	public function __construct(
		int $seconds,
		private \Closure $tickUsage,
		private \Closure $queuedTasks,
		private \Closure $build,
		private \Closure $onDone,
		private \Closure $onFailed
	){
		$this->targetTicks = max(self::MIN_SECONDS, min(self::MAX_SECONDS, $seconds)) * Server::TARGET_TICKS_PER_SECOND;
	}

	/**
	 * Starts a check on the running server. Returns false if one is already running.
	 *
	 * @phpstan-param \Closure(DiagnosisReport) : void $onDone   called on the main thread when the sample is complete
	 * @phpstan-param \Closure(string) : void          $onFailed called instead if the check could not finish
	 */
	public static function begin(Server $server, int $seconds, \Closure $onDone, \Closure $onFailed) : bool{
		$sampler = new self(
			$seconds,
			fn() : float => $server->getTickUsage(),
			fn() : int => array_sum($server->getAsyncPool()->getTaskQueueSizes()),
			fn(TimingsBreakdown $breakdown, array $tickMs, float $secs, float $queued, array $notes) : DiagnosisReport => self::buildReport($server, $breakdown, $tickMs, $secs, $queued, $notes),
			$onDone,
			$onFailed
		);
		return $sampler->start();
	}

	public static function isRunning() : bool{
		return self::$running !== null;
	}

	/**
	 * Hook for FenixHooks::onTick().
	 */
	public static function tickRunning() : void{
		self::$running?->tick();
	}

	/**
	 * @internal for tests: forget a running check without touching timings
	 */
	public static function reset() : void{
		self::$running?->unregisterCallbacks();
		self::$running = null;
	}

	public function start() : bool{
		if(self::$running !== null){
			return false;
		}
		$this->enabledTimings = !TimingsHandler::isEnabled();
		if($this->enabledTimings){
			TimingsHandler::setEnabled();
		}else{
			foreach(TimingsBreakdown::captureRecords() as $id => $record){
				$this->baseline[$id] = ["total" => $record["total"], "count" => $record["count"], "peak" => $record["peak"]];
			}
		}
		// someone else switching timings off or resetting them during the check
		$this->toggleCallback = function(bool $enable) : void{
			if(!$enable){
				$this->aborted = true;
			}
		};
		$this->reloadCallback = function() : void{
			$this->baseline = [];
			$this->wasReset = true;
		};
		TimingsHandler::getToggleCallbacks()->add($this->toggleCallback);
		TimingsHandler::getReloadCallbacks()->add($this->reloadCallback);
		$this->startNs = hrtime(true);
		self::$running = $this;
		return true;
	}

	private function unregisterCallbacks() : void{
		if($this->toggleCallback !== null){
			TimingsHandler::getToggleCallbacks()->remove($this->toggleCallback);
			$this->toggleCallback = null;
		}
		if($this->reloadCallback !== null){
			TimingsHandler::getReloadCallbacks()->remove($this->reloadCallback);
			$this->reloadCallback = null;
		}
	}

	public function tick() : void{
		if($this->aborted){
			$this->stop();
			self::safely(fn() => ($this->onFailed)("diag.timingsOff"));
			return;
		}
		$now = hrtime(true);
		if($this->lastTickNs !== 0){
			// getTickUsage() is the previous tick's work as a share of 50 ms, capped at 100 %; when the server is
			// overloaded, the time between two ticks is the real tick length.
			$usage = ($this->tickUsage)();
			$this->tickMs[] = $usage < 100 ? $usage / 100 * DiagnosisReport::TICK_BUDGET_MS : ($now - $this->lastTickNs) / 1e6;
		}
		$this->lastTickNs = $now;
		$this->queuedSum += ($this->queuedTasks)();

		if(count($this->tickMs) >= $this->targetTicks){
			$this->finish($now);
		}
	}

	/** Ends the check: no longer running, callbacks removed, timings switched off again if this check switched them on. */
	private function stop() : void{
		if(self::$running === $this){
			self::$running = null;
		}
		$this->unregisterCallbacks();
		if($this->enabledTimings && !$this->aborted){
			TimingsHandler::setEnabled(false);
		}
		$this->enabledTimings = false;
	}

	private function finish(int $now) : void{
		$report = null;
		$error = null;
		try{
			$notes = [];
			if(!$this->enabledTimings && !$this->wasReset){
				$notes[] = self::NOTE_ALREADY_ON;
			}
			if($this->wasReset){
				$notes[] = self::NOTE_RESET;
			}
			$breakdown = new TimingsBreakdown(TimingsBreakdown::captureRecords(), $this->baseline);
			$queued = count($this->tickMs) > 0 ? $this->queuedSum / (count($this->tickMs) + 1) : 0.0;
			$report = ($this->build)($breakdown, $this->tickMs, ($now - $this->startNs) / 1e9, $queued, $notes);
		}catch(\Throwable $e){
			$error = $e->getMessage();
		}finally{
			$this->stop();
		}
		if($report !== null){
			self::safely(fn() => ($this->onDone)($report));
		}else{
			self::safely(fn() => ($this->onFailed)($error ?? "?"));
		}
	}

	/**
	 * Runs a report callback; whatever it throws is logged and never reaches Server::tick().
	 *
	 * @phpstan-param \Closure() : void $callback
	 */
	private static function safely(\Closure $callback) : void{
		try{
			$callback();
		}catch(\Throwable $e){
			\GlobalLogger::get()->logException($e);
		}
	}

	/**
	 * @param float[]  $tickMs
	 * @param string[] $notes
	 * @phpstan-param list<float>  $tickMs
	 * @phpstan-param list<string> $notes
	 */
	private static function buildReport(Server $server, TimingsBreakdown $breakdown, array $tickMs, float $seconds, float $queued, array $notes) : DiagnosisReport{
		$cfg = $server->getConfigGroup();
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
			"queued" => $queued,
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
		return new DiagnosisReport($breakdown, $tickMs, $seconds, $worlds, $memory, $settings, $profile, PerformanceProfiles::isLowResourceMachine(), $notes);
	}
}
