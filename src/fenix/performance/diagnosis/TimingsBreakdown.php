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

use pocketmine\timings\Timings;
use pocketmine\timings\TimingsRecord;
use pocketmine\utils\Utils;
use function array_slice;
use function arsort;
use function in_array;
use function max;
use function str_contains;

/**
 * Turns the existing timings records (the same data /timings reports) into a few plain-language categories.
 *
 * Every record's self time (its total minus the time of the records started inside it) goes to exactly one category:
 * the first rule matching the record's timer name, or else the category of the record it was started in. This way
 * the categories never count the same nanosecond twice and add up to the full tick time.
 */
final class TimingsBreakdown{
	public const CAT_WORLD = "world";
	public const CAT_RANDOM_TICK = "randomTick";
	public const CAT_ENTITIES = "entities";
	public const CAT_BLOCK_ENTITIES = "blockEntities";
	public const CAT_CHUNK_LOAD = "chunkLoad";
	public const CAT_CHUNK_GEN = "chunkGen";
	public const CAT_CHUNK_SEND = "chunkSend";
	public const CAT_SAVE = "save";
	public const CAT_NETWORK = "network";
	public const CAT_PLUGINS = "plugins";
	public const CAT_ASYNC = "async";
	public const CAT_GC = "gc";
	public const CAT_OTHER = "other";

	/** Timer name fragment => category, checked in order. */
	private const RULES = [
		"Garbage Collector" => self::CAT_GC,
		"Random Chunk Updates" => self::CAT_RANDOM_TICK,
		"Block Entity Tick" => self::CAT_BLOCK_ENTITIES,
		"Entity Tick" => self::CAT_ENTITIES,
		"Chunk Population" => self::CAT_CHUNK_GEN,
		"Chunk Load" => self::CAT_CHUNK_LOAD,
		"Player Send Chunk" => self::CAT_CHUNK_SEND,
		"Player Network Send - Chunks" => self::CAT_CHUNK_SEND,
		"Player Order Chunks" => self::CAT_CHUNK_SEND,
		"Data Save" => self::CAT_SAVE,
		"Chunk Save" => self::CAT_SAVE,
		"Scheduler - Async Tasks" => self::CAT_ASYNC,
		"World Tick" => self::CAT_WORLD,
		"Connection Handler" => self::CAT_NETWORK,
		"Player Network" => self::CAT_NETWORK,
	];

	private const FULL_TICK = "Full Server Tick";
	/** Started exactly once per tick (Full Server Tick is also started by every mid-tick interruption). */
	private const TICK_CYCLE = "Server Tick Update Cycle";
	private const NOT_PLUGIN_GROUPS = [Timings::GROUP_MINECRAFT, "Events"];

	/** @var array<string, float> category => nanoseconds */
	private array $categoryNs = [];
	/** @var array<string, int> category => longest single run in nanoseconds */
	private array $categoryPeakNs = [];
	/** @var array<string, float> plugin => nanoseconds */
	private array $pluginNs = [];
	/** @var array<string, float> timer name => nanoseconds (total, for the detailed report) */
	private array $timerNs = [];
	private float $fullTickNs = 0;
	private int $fullTickCount = 0;
	private int $fullTickPeakNs = 0;

	/**
	 * @param array<int, array{parent: int|null, name: string, group: string, total: float, count: int, peak: int}> $records  id => record
	 * @param array<int, array{total: float, count: int, peak: int}>                                                $baseline id => values when the sample started (empty if timings were just enabled)
	 */
	public function __construct(array $records, array $baseline = []){
		$total = [];
		$peak = [];
		$count = [];
		foreach($records as $id => $record){
			$base = $baseline[$id] ?? null;
			$total[$id] = max(0.0, $record["total"] - ($base !== null ? $base["total"] : 0.0));
			$count[$id] = max(0, $record["count"] - ($base !== null ? $base["count"] : 0));
			// a record's peak covers its whole life: it only belongs to this window if it grew during the window. When
			// timings were already on, a spike inside the window that is smaller than an earlier one is therefore not
			// visible here (the report's "slowest tick", measured by the sampler itself, still shows it).
			$peak[$id] = $base === null || $record["peak"] > $base["peak"] ? $record["peak"] : 0;
		}
		$childNs = [];
		foreach($records as $id => $record){
			$parent = $record["parent"];
			if($parent !== null && isset($records[$parent])){
				$childNs[$parent] = ($childNs[$parent] ?? 0.0) + $total[$id];
			}
		}

		$categoryCache = [];
		foreach($records as $id => $record){
			$self = max(0.0, $total[$id] - ($childNs[$id] ?? 0.0));
			[$category, $plugin] = $this->classify($id, $records, $categoryCache);
			$this->categoryNs[$category] = ($this->categoryNs[$category] ?? 0.0) + $self;
			if($plugin !== null){
				$this->pluginNs[$plugin] = ($this->pluginNs[$plugin] ?? 0.0) + $self;
			}
			$ownCategory = self::ruleFor($record["name"]);
			if($ownCategory !== null){
				$this->categoryPeakNs[$ownCategory] = max($this->categoryPeakNs[$ownCategory] ?? 0, $peak[$id]);
			}
			$this->timerNs[$record["name"]] = ($this->timerNs[$record["name"]] ?? 0.0) + $total[$id];
			if($record["name"] === self::TICK_CYCLE){
				$this->fullTickCount += $count[$id];
			}
			if($record["name"] === self::FULL_TICK){
				$this->fullTickNs += $total[$id];
				$this->fullTickPeakNs = max($this->fullTickPeakNs, $peak[$id]);
			}
		}
		arsort($this->pluginNs);
		arsort($this->timerNs);
	}

	/**
	 * Reads the live records of the main thread.
	 *
	 * @return array<int, array{parent: int|null, name: string, group: string, total: float, count: int, peak: int}>
	 */
	public static function captureRecords() : array{
		$result = [];
		foreach(TimingsRecord::getAll() as $id => $record){
			$result[$id] = [
				"parent" => $record->getParentId(),
				"name" => $record->getName(),
				"group" => $record->getGroup(),
				"total" => $record->getTotalTime(),
				"count" => $record->getCount(),
				"peak" => $record->getPeakTime(),
			];
		}
		return $result;
	}

	private static function ruleFor(string $name) : ?string{
		foreach(self::RULES as $fragment => $category){
			if(str_contains($name, $fragment)){
				return $category;
			}
		}
		return null;
	}

	/**
	 * @param array<int, array{parent: int|null, name: string, group: string, total: float, count: int, peak: int}> $records
	 * @param array<int, array{0: string, 1: string|null}>                                                          $cache
	 * @return array{0: string, 1: string|null} category, plugin name
	 */
	private function classify(int $id, array $records, array &$cache) : array{
		if(isset($cache[$id])){
			return $cache[$id];
		}
		$record = $records[$id];
		if(!in_array($record["group"], self::NOT_PLUGIN_GROUPS, true)){
			return $cache[$id] = [self::CAT_PLUGINS, $record["group"]];
		}
		$rule = self::ruleFor($record["name"]);
		if($rule !== null){
			return $cache[$id] = [$rule, null];
		}
		$parent = $record["parent"];
		if($parent !== null && isset($records[$parent])){
			return $cache[$id] = $this->classify($parent, $records, $cache);
		}
		return $cache[$id] = [self::CAT_OTHER, null];
	}

	/** Number of server ticks covered. */
	public function getTicks() : int{ return $this->fullTickCount; }

	/** Average milliseconds per tick of real work (sleep excluded). */
	public function getAverageTickMs() : float{
		return $this->fullTickCount > 0 ? $this->fullTickNs / $this->fullTickCount / 1e6 : 0.0;
	}

	public function getLongestTickMs() : float{ return $this->fullTickPeakNs / 1e6; }

	/** @return array<string, float> category => milliseconds per tick, biggest first */
	public function getCategoryMsPerTick() : array{
		$result = [];
		foreach(Utils::stringifyKeys($this->categoryNs) as $category => $ns){
			$result[$category] = $this->fullTickCount > 0 ? $ns / $this->fullTickCount / 1e6 : 0.0;
		}
		arsort($result);
		return $result;
	}

	public function getCategoryPeakMs(string $category) : float{
		return ($this->categoryPeakNs[$category] ?? 0) / 1e6;
	}

	/** @return array<string, float> plugin => milliseconds per tick, biggest first */
	public function getPluginMsPerTick() : array{
		$result = [];
		foreach(Utils::stringifyKeys($this->pluginNs) as $plugin => $ns){
			$result[$plugin] = $this->fullTickCount > 0 ? $ns / $this->fullTickCount / 1e6 : 0.0;
		}
		return $result;
	}

	/** @return array<string, float> timer => milliseconds per tick (inclusive), biggest first */
	public function getTimerMsPerTick(int $limit) : array{
		$result = [];
		foreach(Utils::stringifyKeys(array_slice($this->timerNs, 0, $limit, true)) as $name => $ns){
			$result[$name] = $this->fullTickCount > 0 ? $ns / $this->fullTickCount / 1e6 : 0.0;
		}
		return $result;
	}
}
