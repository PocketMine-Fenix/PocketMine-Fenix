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
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Config;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function file_exists;
use function random_bytes;
use function sys_get_temp_dir;
use function unlink;
use const INF;
use const NAN;
use const PHP_INT_MAX;

class ChunkMemoryGuardTest extends TestCase{
	private const MB = 1048576;

	protected function tearDown() : void{
		ChunkMemoryGuard::reset();
	}

	private static function settings(int $start = 55, int $stop = 50, bool $enabled = true) : ChunkMemoryGuardSettings{
		return new ChunkMemoryGuardSettings($enabled, $start / 100, $stop / 100);
	}

	public function testStartsAtTheThresholdAndStopsWithAGap() : void{
		$s = self::settings();
		$limit = 1024 * self::MB;
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($s, false, 563 * self::MB, $limit), "below 55% nothing changes");
		self::assertTrue(ChunkMemoryGuard::shouldBeActive($s, false, 564 * self::MB, $limit), "at 55% (563.2 MB) it starts");
		self::assertTrue(ChunkMemoryGuard::shouldBeActive($s, true, 540 * self::MB, $limit), "between 50% and 55% it keeps going");
		self::assertTrue(ChunkMemoryGuard::shouldBeActive($s, true, 512 * self::MB, $limit), "exactly 50% still counts as above");
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($s, true, 511 * self::MB, $limit), "below 50% it stops");
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($s, false, 540 * self::MB, $limit), "between the thresholds it does not start");
	}

	public function testThresholdsFollowTheSettings() : void{
		$s = self::settings(80, 70);
		$limit = 1000 * self::MB;
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($s, false, 790 * self::MB, $limit));
		self::assertTrue(ChunkMemoryGuard::shouldBeActive($s, false, 800 * self::MB, $limit));
		self::assertTrue(ChunkMemoryGuard::shouldBeActive($s, true, 700 * self::MB, $limit));
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($s, true, 699 * self::MB, $limit));
	}

	public function testOffSwitchMeansNeverActive() : void{
		$off = self::settings(enabled: false);
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($off, false, 1000 * self::MB, 1000 * self::MB));
		self::assertFalse(ChunkMemoryGuard::shouldBeActive($off, true, 1000 * self::MB, 1000 * self::MB));
	}

	public function testNoLimitMeansNeverActive() : void{
		self::assertFalse(ChunkMemoryGuard::shouldBeActive(self::settings(), false, PHP_INT_MAX, 0));
		self::assertFalse(ChunkMemoryGuard::shouldBeActive(self::settings(), true, PHP_INT_MAX, 0));
	}

	public function testBudgetGrowsWithPressure() : void{
		$s = self::settings();
		$limit = 1000 * self::MB;
		self::assertSame(ChunkMemoryGuard::MIN_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 500 * self::MB, $limit), "below start (still active between stop and start)");
		self::assertSame(ChunkMemoryGuard::MIN_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 550 * self::MB, $limit));
		self::assertEqualsWithDelta(27.5, ChunkMemoryGuard::budgetMilliseconds($s, 625 * self::MB, $limit), 0.01, "half way between 55% and 70%");
		self::assertEqualsWithDelta(ChunkMemoryGuard::MAX_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 700 * self::MB, $limit), 0.001);
		self::assertSame(ChunkMemoryGuard::MAX_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 990 * self::MB, $limit), "capped");
		self::assertSame(0.0, ChunkMemoryGuard::budgetMilliseconds($s, 990 * self::MB, 0));
	}

	public function testBudgetJumpsWhenAllocatedMemoryNearsTheLimit() : void{
		$s = self::settings();
		$limit = 1000 * self::MB;
		// used memory says "light pressure", but memory_limit is enforced on what PHP allocated
		self::assertSame(ChunkMemoryGuard::MIN_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 550 * self::MB, $limit, 799 * self::MB));
		self::assertSame(ChunkMemoryGuard::EMERGENCY_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 560 * self::MB, $limit, 800 * self::MB));
		self::assertSame(ChunkMemoryGuard::EMERGENCY_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 900 * self::MB, $limit, 1000 * self::MB));
		self::assertGreaterThan(ChunkMemoryGuard::MAX_MS_PER_TICK, ChunkMemoryGuard::EMERGENCY_MS_PER_TICK);
		self::assertSame(0.0, ChunkMemoryGuard::budgetMilliseconds($s, 900 * self::MB, 0, 1000 * self::MB));
	}

	public function testOnlyChunksNobodyNeedsMayBeUnloaded() : void{
		self::assertTrue(ChunkMemoryGuard::mayUnload(false, false, false, true, true), "autosave on: saved on unload, even when dirty");
		self::assertTrue(ChunkMemoryGuard::mayUnload(false, false, false, false, false), "autosave off, nothing to lose");
		self::assertFalse(ChunkMemoryGuard::mayUnload(true, false, false, true, false), "a player or a generation task holds it");
		self::assertFalse(ChunkMemoryGuard::mayUnload(false, true, false, true, false), "spawn chunk");
		self::assertFalse(ChunkMemoryGuard::mayUnload(false, false, true, true, false), "locked (async edit or generation)");
		self::assertFalse(ChunkMemoryGuard::mayUnload(false, false, false, false, true), "autosave off: the changes would be discarded");
		self::assertFalse(ChunkMemoryGuard::mayUnload(false, false, false, true, null), "not loaded");
	}

	public function testBudgetCurveMovesWithStartPercent() : void{
		$s = self::settings(80, 70);
		$limit = 1000 * self::MB;
		self::assertSame(ChunkMemoryGuard::MIN_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 800 * self::MB, $limit));
		self::assertEqualsWithDelta(27.5, ChunkMemoryGuard::budgetMilliseconds($s, 875 * self::MB, $limit), 0.01);
		self::assertSame(ChunkMemoryGuard::MAX_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds($s, 960 * self::MB, $limit));
	}

	public function testMemoryLimitParsing() : void{
		self::assertSame(1024 * self::MB, ChunkMemoryGuard::memoryLimitBytes("1024M"));
		self::assertSame(1024 * self::MB, ChunkMemoryGuard::memoryLimitBytes("1024m"));
		self::assertSame(2 * 1024 * self::MB, ChunkMemoryGuard::memoryLimitBytes("2G"));
		self::assertSame(512 * 1024, ChunkMemoryGuard::memoryLimitBytes("512k"));
		self::assertSame(123456, ChunkMemoryGuard::memoryLimitBytes("123456"));
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes("-1"), "-1 is unlimited (memory.main-hard-limit: 0)");
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes("nonsense"));
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes("1024MB"));
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes(""));
	}

	public function testCandidatesMustHaveBeenUnusedInThePreviousScanAndGoOldestFirst() : void{
		// world 1: chunks 10, 11, 12 loaded in that order; 13 was not unused in the previous scan (just left by a player)
		[$queues, $seen] = ChunkMemoryGuard::selectCandidates(
			[1 => [10, 11, 12, 13], 2 => [20]],
			[1 => [10 => true, 11 => true, 12 => true, 99 => true], 2 => []]
		);
		self::assertSame([1 => [12, 11, 10]], $queues, "next one at the end: 10 (loaded first) goes first; 13 and world 2 wait");
		self::assertSame([1 => [10 => true, 11 => true, 12 => true, 13 => true], 2 => [20 => true]], $seen);

		// the next scan: 13 and 20 are now candidates
		[$queues] = ChunkMemoryGuard::selectCandidates([1 => [13], 2 => [20]], $seen);
		self::assertSame([1 => [13], 2 => [20]], $queues);
	}

	public function testFirstScanAfterSwitchingOnUnloadsNothing() : void{
		[$queues] = ChunkMemoryGuard::selectCandidates([1 => [1, 2, 3]], []);
		self::assertSame([], $queues);
	}

	public function testUnloadsTakeTurnsBetweenWorlds() : void{
		$queues = [1 => [12, 11, 10], 2 => [21, 20]];
		$calls = [];
		$result = ChunkMemoryGuard::unloadFromQueues($queues, function(int $world, int $hash) use (&$calls) : int{
			$calls[] = "$world:$hash";
			return ChunkMemoryGuard::RESULT_UNLOADED;
		}, 96, fn() => true);
		self::assertSame(["1:10", "2:20", "1:11", "2:21", "1:12"], $calls);
		self::assertSame(5, $result["unloaded"]);
		self::assertSame([], $queues);
	}

	public function testAttemptLimitAndTimeLimitStopTheLoop() : void{
		$queues = [1 => [5, 4, 3, 2, 1]];
		$result = ChunkMemoryGuard::unloadFromQueues($queues, fn() => ChunkMemoryGuard::RESULT_UNLOADED, 2, fn() => true);
		self::assertSame(2, $result["unloaded"]);
		self::assertSame([1 => [5, 4, 3]], $queues, "the rest waits for the next tick");

		$time = 2;
		$result = ChunkMemoryGuard::unloadFromQueues($queues, fn() => ChunkMemoryGuard::RESULT_UNLOADED, 96, function() use (&$time) : bool{
			return $time-- > 0;
		});
		self::assertSame(2, $result["unloaded"]);
		self::assertSame([1 => [5]], $queues);
	}

	public function testSkippedChunksDoNotCountAgainstTheLimit() : void{
		$queues = [1 => [6, 5, 4, 3, 2, 1]];
		$result = ChunkMemoryGuard::unloadFromQueues($queues, fn(int $w, int $hash) => $hash <= 4 ? ChunkMemoryGuard::RESULT_SKIPPED : ChunkMemoryGuard::RESULT_UNLOADED, 2, fn() => true);
		self::assertSame(2, $result["unloaded"]);
		self::assertSame([], $queues);
	}

	public function testCancelledUnloadsAreReportedAndCannotMakeItSpin() : void{
		// a plugin cancels every ChunkUnloadEvent: each chunk is tried once, the loop ends, and the refusals come back so
		// the guard leaves those chunks alone for REFUSED_RETRY_TICKS
		$queues = [1 => [3, 2, 1], 2 => [7]];
		$calls = 0;
		$result = ChunkMemoryGuard::unloadFromQueues($queues, function() use (&$calls) : int{
			$calls++;
			return ChunkMemoryGuard::RESULT_REFUSED;
		}, 96, fn() => true);
		self::assertSame(4, $calls);
		self::assertSame(0, $result["unloaded"]);
		self::assertSame([[1, 1], [2, 7], [1, 2], [1, 3]], $result["refused"]);
		self::assertSame([], $queues);
	}

	public function testRefusalsCountAgainstTheLimit() : void{
		$queues = [1 => [3, 2, 1]];
		$result = ChunkMemoryGuard::unloadFromQueues($queues, fn() => ChunkMemoryGuard::RESULT_REFUSED, 2, fn() => true);
		self::assertCount(2, $result["refused"]);
		self::assertSame([1 => [3]], $queues);
	}

	public function testSettingsDefaults() : void{
		$s = ChunkMemoryGuardSettings::parse(null, null, null);
		self::assertTrue($s->enabled, "servers whose pocketmine.yml predates the setting get the guard on");
		self::assertSame(0.55, $s->startFraction);
		self::assertSame(0.50, $s->stopFraction);
		self::assertCount(3, $s->problems, "unusable values are reported (fromConfig() never passes null: getProperty() gives the default)");

		$d = ChunkMemoryGuardSettings::parse(true, 55, 50);
		self::assertSame([], $d->problems);
		self::assertEquals(ChunkMemoryGuardSettings::defaults(), $d);
	}

	public function testSettingsFromTheCommandLineAreStrings() : void{
		self::assertFalse(ChunkMemoryGuardSettings::parse("false", "55", "50")->enabled, "(bool) \"false\" would be true");
		self::assertFalse(ChunkMemoryGuardSettings::parse("0", "55", "50")->enabled);
		self::assertFalse(ChunkMemoryGuardSettings::parse("off", "55", "50")->enabled);
		self::assertFalse(ChunkMemoryGuardSettings::parse(false, 55, 50)->enabled);
		self::assertTrue(ChunkMemoryGuardSettings::parse("on", "55", "50")->enabled);
		$s = ChunkMemoryGuardSettings::parse("true", " 70 ", "60.5");
		self::assertSame(0.70, $s->startFraction);
		self::assertSame(0.605, $s->stopFraction);
		self::assertSame([], $s->problems);
	}

	public function testInvalidSettingsFallBackToDefaults() : void{
		$s = ChunkMemoryGuardSettings::parse("maybe", "lots", 50);
		self::assertTrue($s->enabled);
		self::assertSame(0.55, $s->startFraction);
		self::assertSame([ChunkMemoryGuardSettings::CONFIG_ENABLED, ChunkMemoryGuardSettings::CONFIG_START_PERCENT], $s->problems);

		$s = ChunkMemoryGuardSettings::parse(true, 99, 50);
		self::assertSame(0.55, $s->startFraction, "above 95% there is no room left to react");

		$s = ChunkMemoryGuardSettings::parse(true, 70, 80);
		self::assertSame(0.70, $s->startFraction);
		self::assertSame(0.65, $s->stopFraction, "stop must be below start: the default gap is kept");
		self::assertSame([ChunkMemoryGuardSettings::CONFIG_STOP_PERCENT], $s->problems);

		$s = ChunkMemoryGuardSettings::parse(true, NAN, INF);
		self::assertSame(0.55, $s->startFraction, ".nan in YAML");
		self::assertSame(0.50, $s->stopFraction, ".inf in YAML");

		$s = ChunkMemoryGuardSettings::parse(true, 10, 2);
		self::assertSame(0.10, $s->startFraction);
		self::assertSame(0.05, $s->stopFraction);
	}

	public function testSettingsAreReadFromPocketmineYml() : void{
		$dir = sys_get_temp_dir();
		$yml = Path::join($dir, "guard-" . bin2hex(random_bytes(4)) . ".yml");
		$props = Path::join($dir, "guard-" . bin2hex(random_bytes(4)) . ".properties");
		try{
			$group = new ServerConfigGroup(
				new Config($yml, Config::YAML, ["memory" => ["chunk-memory-guard" => ["enabled" => false, "start-percent" => 75, "stop-percent" => 65]]]),
				new Config($props, Config::PROPERTIES, [])
			);
			$s = ChunkMemoryGuardSettings::fromConfig($group);
			self::assertFalse($s->enabled);
			self::assertSame(0.75, $s->startFraction);
			self::assertSame(0.65, $s->stopFraction);
			self::assertSame([], $s->problems);

			$old = new ServerConfigGroup(new Config($yml . ".old", Config::YAML, ["memory" => ["main-hard-limit" => 1024]]), new Config($props, Config::PROPERTIES, []));
			$s = ChunkMemoryGuardSettings::fromConfig($old);
			self::assertEquals(ChunkMemoryGuardSettings::defaults(), $s, "a pocketmine.yml without the keys gets the defaults, without warnings");
		}finally{
			foreach([$yml, $yml . ".old", $props] as $f){
				if(file_exists($f)){
					unlink($f);
				}
			}
		}
	}
}
