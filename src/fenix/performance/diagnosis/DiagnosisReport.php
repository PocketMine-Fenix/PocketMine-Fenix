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

use pocketmine\fenix\performance\diagnosis\TimingsBreakdown as T;
use pocketmine\fenix\performance\Messages;
use pocketmine\utils\Utils;
use function array_column;
use function array_filter;
use function array_key_first;
use function array_map;
use function array_slice;
use function array_sum;
use function array_values;
use function arsort;
use function count;
use function is_bool;
use function max;
use function min;
use function number_format;
use function round;
use function sprintf;

/**
 * Plain-language performance report built from a timings sample plus a snapshot of the server state.
 * Pure data in, text out, so it can be unit tested without a running server.
 */
final class DiagnosisReport{
	public const TICK_BUDGET_MS = 50.0;
	/** A category or plugin is worth a suggestion when it costs this much per tick (5 % of the 50 ms budget). */
	public const SUGGEST_MS = 2.5;
	/** A single run longer than this is a freeze players notice. */
	public const SPIKE_MS = 100.0;
	/**
	 * Main-thread memory per loaded chunk, measured with tools/fenix-bench (fixed world, see PERFORMANCE.md).
	 * Used only to estimate the memory of each world.
	 */
	public const MB_PER_CHUNK = 0.02;
	/** π·10² ≈ 314 chunks is what one player at view-distance 10 needs; above ~1.5 times that, chunks dominate. */
	public const CHUNKS_PER_PLAYER_WARN = 470;

	public const VERDICT_HEALTHY = "good";
	public const VERDICT_BUSY = "busy";
	public const VERDICT_LAGGING = "lagging";
	public const VERDICT_SPIKY = "spiky";

	/** @var list<array{0: string, 1: list<string>}> */
	private array $suggestions = [];
	private string $verdict;
	private float $tps;
	private float $meanMs;
	private float $maxMs;
	private int $slowTicks;
	private int $tickCount;

	/**
	 * @param float[]                                                                                                                  $tickMs       duration of every sampled tick
	 * @param list<array{name: string, chunks: int, ticking: int, entities: int, items: int, players: int, types: array<string, int>}> $worlds
	 * @param array{main: float, limit: float, process: float|null, workers: int, queued: float}                                       $memory       MB, async workers, mean async tasks waiting
	 * @param array<string, int|bool|string>                                                                                           $settings     effective values of the settings the suggestions mention
	 * @param bool                                                                                                                     $lowResources the machine has at most 2 cores or (when known) at most 2 GB of memory
	 * @param string[]                                                                                                                 $timingsNotes message keys explaining how timings were used (already on, reset during the check)
	 * @phpstan-param list<string> $timingsNotes
	 */
	public function __construct(
		private T $timings,
		array $tickMs,
		private float $seconds,
		private array $worlds,
		private array $memory,
		private array $settings,
		private ?string $profile,
		private bool $lowResources = false,
		private array $timingsNotes = []
	){
		$count = $this->tickCount = count($tickMs);
		$this->tps = $seconds > 0 ? min(20.0, $count / $seconds) : 0.0;
		$this->meanMs = $count > 0 ? array_sum($tickMs) / $count : $timings->getAverageTickMs();
		$this->maxMs = $count > 0 ? max($tickMs) : $timings->getLongestTickMs();
		$this->slowTicks = count(array_filter($tickMs, fn(float $ms) : bool => $ms > self::TICK_BUDGET_MS));

		if($this->tps < 19.0){
			$this->verdict = self::VERDICT_LAGGING;
		}elseif($this->meanMs >= 0.6 * self::TICK_BUDGET_MS){
			$this->verdict = self::VERDICT_BUSY;
		}elseif(($count > 0 && $this->slowTicks / $count >= 0.01) || $this->maxMs >= 3 * self::TICK_BUDGET_MS){
			$this->verdict = self::VERDICT_SPIKY;
		}else{
			$this->verdict = self::VERDICT_HEALTHY;
		}
		$this->buildSuggestions();
	}

	private function setting(string $key) : string{
		$v = $this->settings[$key] ?? "?";
		return is_bool($v) ? ($v ? "true" : "false") : (string) $v;
	}

	private function suggest(string $key, string ...$params) : void{
		$this->suggestions[] = [$key, array_values($params)];
	}

	private static function ms(float $ms) : string{
		return number_format($ms, $ms >= 10 ? 1 : 2, ".", "");
	}

	private function buildSuggestions() : void{
		$cat = $this->timings->getCategoryMsPerTick();
		$players = array_sum(array_column($this->worlds, "players"));
		$chunks = array_sum(array_column($this->worlds, "chunks"));
		$entities = array_sum(array_column($this->worlds, "entities"));

		if(($cat[T::CAT_RANDOM_TICK] ?? 0) >= self::SUGGEST_MS){
			$this->suggest("sug.randomTick", self::ms($cat[T::CAT_RANDOM_TICK]), $this->setting("chunk-ticking.tick-radius"), $this->setting("chunk-ticking.blocks-per-subchunk-per-tick"));
		}
		if(($cat[T::CAT_ENTITIES] ?? 0) >= self::SUGGEST_MS){
			$mostItems = null;
			foreach($this->worlds as $world){
				if($world["items"] >= 300 && ($mostItems === null || $world["items"] > $mostItems["items"])){
					$mostItems = $world;
				}
			}
			if($mostItems !== null){
				$this->suggest("sug.items", (string) $mostItems["items"], $mostItems["name"], self::ms($cat[T::CAT_ENTITIES]));
			}else{
				$types = [];
				foreach($this->worlds as $world){
					foreach(Utils::stringifyKeys($world["types"]) as $type => $n){
						$types[$type] = ($types[$type] ?? 0) + $n;
					}
				}
				arsort($types);
				$this->suggest("sug.entities", self::ms($cat[T::CAT_ENTITIES]), (string) $entities, (string) (array_key_first($types) ?? "?"));
			}
		}
		if(($cat[T::CAT_CHUNK_GEN] ?? 0) >= self::SUGGEST_MS){
			$this->suggest("sug.generation", self::ms($cat[T::CAT_CHUNK_GEN]), (string) $this->memory["workers"]);
		}
		if(($cat[T::CAT_CHUNK_LOAD] ?? 0) >= self::SUGGEST_MS){
			$this->suggest("sug.chunkLoad", self::ms($cat[T::CAT_CHUNK_LOAD]), $this->setting("view-distance"), $this->setting("chunk-sending.per-tick"));
		}
		if($this->timings->getCategoryPeakMs(T::CAT_SAVE) >= self::SPIKE_MS){
			$autosave = (int) $this->setting("ticks-per.autosave");
			$this->suggest("sug.save", self::ms($this->timings->getCategoryPeakMs(T::CAT_SAVE)), (string) $autosave, (string) round($autosave / 1200, 1));
		}
		if($this->timings->getCategoryPeakMs(T::CAT_GC) >= self::SPIKE_MS){
			$this->suggest("sug.gc", self::ms($this->timings->getCategoryPeakMs(T::CAT_GC)));
		}
		if(($cat[T::CAT_NETWORK] ?? 0) >= 2 * self::SUGGEST_MS && ($this->setting("network.async-compression") !== "true" || (int) $this->setting("network.compression-level") > 6)){
			$this->suggest("sug.network", self::ms($cat[T::CAT_NETWORK]), $this->setting("network.async-compression"), $this->setting("network.compression-level"));
		}
		$shown = 0;
		foreach(Utils::stringifyKeys($this->timings->getPluginMsPerTick()) as $plugin => $ms){
			if($ms < self::SUGGEST_MS || $shown++ >= 3){
				break;
			}
			$this->suggest("sug.plugin", $plugin, self::ms($ms), (string) round($ms / self::TICK_BUDGET_MS * 100));
		}
		if($this->memory["limit"] > 0 && $this->memory["main"] / $this->memory["limit"] >= 0.75){
			$this->suggest("sug.memory", (string) round($this->memory["main"] / $this->memory["limit"] * 100), (string) round($this->memory["limit"]));
		}
		$memoryShare = $this->memory["limit"] > 0 ? $this->memory["main"] / $this->memory["limit"] : 0.0;
		if($players > 0 && $chunks / $players > self::CHUNKS_PER_PLAYER_WARN && (int) $this->setting("view-distance") > 10 && ($this->verdict !== self::VERDICT_HEALTHY || $memoryShare >= 0.5)){
			$this->suggest("sug.viewDistance", (string) $chunks, (string) $players, $this->setting("view-distance"));
		}
		if($this->memory["workers"] > 0 && $this->memory["queued"] / $this->memory["workers"] >= 2){
			$this->suggest("sug.workers", (string) round($this->memory["queued"]), (string) $this->memory["workers"]);
		}
		if($this->profile === null && $this->verdict !== self::VERDICT_HEALTHY){
			// the profile depends on what the server is for, which the server cannot know: offer the choice the
			// measurements support instead of guessing from the game mode
			$this->suggest($this->lowResources ? "sug.profileLow" : "sug.profileChoice");
		}
	}

	public function getVerdict() : string{ return $this->verdict; }

	public function getTps() : float{ return $this->tps; }

	public function getMeanTickMs() : float{ return $this->meanMs; }

	/**
	 * @return string[] message keys of the suggestions, in order
	 * @phpstan-return list<string>
	 */
	public function getSuggestionKeys() : array{
		return array_map(fn(array $s) : string => $s[0], $this->suggestions);
	}

	/**
	 * Short report for the console or chat.
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function render(string $lang, bool $detailed = false) : array{
		$m = fn(string $key, string ...$params) : string => Messages::get($lang, $key, ...$params);
		$lines = [];
		$lines[] = "=== " . $m("diag.title", (string) round($this->seconds), (string) $this->tickCount) . " ===";
		$lines[] = $m("diag.health",
			number_format($this->tps, 1, ".", ""),
			self::ms($this->meanMs),
			(string) round($this->meanMs / self::TICK_BUDGET_MS * 100),
			self::ms($this->maxMs),
			(string) $this->slowTicks
		);
		$lines[] = $m("diag.verdict." . $this->verdict);
		$lines[] = $m("diag.profile", $this->profile ?? $m("diag.profileNone"));
		foreach($this->timingsNotes as $note){
			$lines[] = $m($note);
		}

		$lines[] = "";
		$lines[] = $m("diag.where");
		$cat = $this->timings->getCategoryMsPerTick();
		$sum = array_sum($cat);
		foreach(Utils::stringifyKeys($cat) as $category => $ms){
			if($ms < 0.05 && !$detailed){
				continue;
			}
			$lines[] = sprintf("  %6s ms %4s%%  %s", self::ms($ms), (string) round($sum > 0 ? $ms / $sum * 100 : 0), $m("cat.$category"));
		}

		$lines[] = "";
		$lines[] = $m("diag.worlds");
		foreach($this->worlds as $world){
			$lines[] = "  " . $m("diag.world",
				$world["name"], (string) $world["chunks"], (string) $world["ticking"], (string) $world["entities"],
				(string) $world["items"], (string) $world["players"], (string) round($world["chunks"] * self::MB_PER_CHUNK)
			);
		}
		$lines[] = $m($this->memory["process"] !== null ? "diag.memory" : "diag.memoryMain",
			(string) round($this->memory["main"]),
			$this->memory["limit"] > 0 ? (string) round($this->memory["limit"]) : "-",
			(string) $this->memory["workers"],
			$this->memory["process"] !== null ? (string) round($this->memory["process"]) : ""
		);

		$plugins = array_filter($this->timings->getPluginMsPerTick(), fn(float $ms) : bool => $ms >= 0.01);
		if(count($plugins) > 0){
			$lines[] = "";
			$lines[] = $m("diag.plugins");
			foreach(Utils::stringifyKeys(array_slice($plugins, 0, $detailed ? 50 : 5, true)) as $plugin => $ms){
				$lines[] = sprintf("  %6s ms  %s", self::ms($ms), $plugin);
			}
		}

		$lines[] = "";
		$lines[] = $m("diag.suggestions");
		if(count($this->suggestions) === 0){
			$lines[] = "  " . $m("diag.noSuggestions");
		}
		foreach($this->suggestions as [$key, $params]){
			$lines[] = "  - " . $m($key, ...$params);
		}

		if($detailed){
			$lines[] = "";
			$lines[] = "Top timers (ms per tick, including nested timers) / Temporizadores principales (ms por tick, incluyendo anidados):";
			foreach(Utils::stringifyKeys($this->timings->getTimerMsPerTick(40)) as $name => $ms){
				$lines[] = sprintf("  %8s  %s", number_format($ms, 3, ".", ""), $name);
			}
			$lines[] = "";
			$lines[] = "Settings / Ajustes:";
			foreach(Utils::stringifyKeys($this->settings) as $key => $_){
				$lines[] = "  $key = " . $this->setting($key);
			}
		}
		return $lines;
	}
}
