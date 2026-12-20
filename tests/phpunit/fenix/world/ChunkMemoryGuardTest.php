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
use function array_filter;
use function array_values;
use function bin2hex;
use function file_exists;
use function in_array;
use function is_string;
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
		// near the limit the guard works harder than the highest budget used-memory pressure alone can give (capped)
		self::assertGreaterThan(
			ChunkMemoryGuard::budgetMilliseconds($s, 990 * self::MB, $limit),
			ChunkMemoryGuard::budgetMilliseconds($s, 560 * self::MB, $limit, 800 * self::MB)
		);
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
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes("1T"), "PHP itself has no T suffix; tick() logs once that the limit cannot be read");
	}

	public function testUnlimitedIsOnlyMinusOne() : void{
		self::assertTrue(ChunkMemoryGuard::isUnlimited("-1"));
		self::assertTrue(ChunkMemoryGuard::isUnlimited(" -1 "));
		self::assertFalse(ChunkMemoryGuard::isUnlimited("1T"), "not understood: logged");
		self::assertFalse(ChunkMemoryGuard::isUnlimited("nonsense"));
		self::assertFalse(ChunkMemoryGuard::isUnlimited(false));
	}

	public function testCandidatesMustHaveBeenUnusedForTheGraceTimeAndGoOldestFirst() : void{
		// world 1: chunks 10, 11, 12 loaded in that order and unused since tick 100; 13 only since tick 115
		[$queues, $since] = ChunkMemoryGuard::selectCandidates(
			[1 => [10, 11, 12, 13], 2 => [20]],
			[1 => [10 => 100, 11 => 100, 12 => 100, 13 => 115, 99 => 100], 2 => []],
			120,
			20
		);
		self::assertSame([1 => [12, 11, 10]], $queues, "next one at the end: 10 (loaded first) goes first; 13 and world 2 wait");
		self::assertSame([1 => [10 => 100, 11 => 100, 12 => 100, 13 => 115], 2 => [20 => 120]], $since, "99 is in use again: forgotten");

		// the next scan: 13 and 20 are now candidates
		[$queues] = ChunkMemoryGuard::selectCandidates([1 => [13], 2 => [20]], $since, 140, 20);
		self::assertSame([1 => [13], 2 => [20]], $queues);
	}

	public function testALongerGraceKeepsChunksLonger() : void{
		[$queues] = ChunkMemoryGuard::selectCandidates([1 => [1, 2]], [1 => [1 => 0, 2 => 100]], 200, 200);
		self::assertSame([1 => [1]], $queues, "unused for 200 ticks: goes; unused for 100: stays");
	}

	public function testAChunkInUseAtOneScanStartsOver() : void{
		[, $since] = ChunkMemoryGuard::selectCandidates([1 => [1]], [], 0, 20);
		[, $since] = ChunkMemoryGuard::selectCandidates([1 => []], $since, 20, 20); // a loader held it at this scan
		[$queues, $since] = ChunkMemoryGuard::selectCandidates([1 => [1]], $since, 40, 20);
		self::assertSame([], $queues);
		self::assertSame([1 => [1 => 40]], $since);
	}

	public function testFirstScanAfterSwitchingOnUnloadsNothing() : void{
		[$queues] = ChunkMemoryGuard::selectCandidates([1 => [1, 2, 3]], [], 500, 0);
		self::assertSame([], $queues, "even with no grace at all, a chunk seen for the first time is not unloaded");
	}

	public function testGraceIsTenSecondsAtTheStartAndOneAtTheEmergencyLevel() : void{
		$s = self::settings();
		$limit = 1000 * self::MB;
		self::assertSame(ChunkMemoryGuard::MAX_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 550 * self::MB, $limit, 550 * self::MB), "at start-percent");
		self::assertSame(ChunkMemoryGuard::MAX_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 510 * self::MB, $limit, 520 * self::MB), "still active between stop and start");
		self::assertEqualsWithDelta(5.5, ChunkMemoryGuard::graceSeconds($s, 600 * self::MB, $limit, 675 * self::MB), 0.0001, "half way between 55% and 80% allocated");
		self::assertEqualsWithDelta(1.36, ChunkMemoryGuard::graceSeconds($s, 600 * self::MB, $limit, 790 * self::MB), 0.0001);
		self::assertEqualsWithDelta(ChunkMemoryGuard::MIN_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 600 * self::MB, $limit, 800 * self::MB), 0.0001, "at the emergency level");
		self::assertSame(ChunkMemoryGuard::MIN_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 900 * self::MB, $limit, 990 * self::MB), "capped");
		self::assertEqualsWithDelta(5.5, ChunkMemoryGuard::graceSeconds($s, 675 * self::MB, $limit), 0.0001, "without the allocated figure, used memory counts");
	}

	public function testGraceShrinksSteadily() : void{
		$s = self::settings();
		$limit = 1000 * self::MB;
		$previous = INF;
		for($mb = 550; $mb <= 800; $mb += 5){
			$grace = ChunkMemoryGuard::graceSeconds($s, $mb * self::MB, $limit, $mb * self::MB);
			self::assertLessThan($previous, $grace, "at $mb MB");
			self::assertLessThanOrEqual(0.181, $previous === INF ? 0.0 : $previous - $grace, "no jumps (5 MB = 0.18 s)");
			$previous = $grace;
		}
	}

	public function testGraceWithAStartAboveTheEmergencyLevel() : void{
		$s = self::settings(90, 85);
		$limit = 1000 * self::MB;
		self::assertSame(ChunkMemoryGuard::MAX_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 700 * self::MB, $limit, 790 * self::MB));
		self::assertSame(ChunkMemoryGuard::MIN_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 900 * self::MB, $limit, 920 * self::MB));
		self::assertSame(ChunkMemoryGuard::MAX_GRACE_SECONDS, ChunkMemoryGuard::graceSeconds($s, 900 * self::MB, 0, 920 * self::MB), "no limit");
	}

	public function testGraceTicks() : void{
		$s = self::settings();
		$limit = 1000 * self::MB;
		self::assertSame(200, ChunkMemoryGuard::graceTicks($s, 550 * self::MB, $limit, 550 * self::MB));
		self::assertSame(110, ChunkMemoryGuard::graceTicks($s, 600 * self::MB, $limit, 675 * self::MB));
		self::assertSame(20, ChunkMemoryGuard::graceTicks($s, 600 * self::MB, $limit, 950 * self::MB), "never less than one scan interval");
	}

	/**
	 * Runs step() $ticks times, one tick = 50 ms of $now.
	 */
	private static function runTicks(int $ticks, ChunkMemoryGuardSettings $s, int $usedMb, int $allocatedMb, FakeGuardWorlds $worlds, RecordingLogger $logger, float &$now) : void{
		for($i = 0; $i < $ticks; $i++){
			ChunkMemoryGuard::step($s, 1000 * self::MB, $usedMb * self::MB, $allocatedMb * self::MB, $now, $worlds, $logger, fn(string $key, array $params) : string => $key . " " . ($params["unloaded"] ?? ""));
			$now += 0.05;
		}
	}

	public function testStepDoesNothingBelowTheThreshold() : void{
		$worlds = new FakeGuardWorlds([1 => [1, 2, 3]]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(400, self::settings(), 540, 600, $worlds, $logger, $now);
		self::assertSame(0, $worlds->scans);
		self::assertSame([], $worlds->unloaded);
		self::assertFalse(ChunkMemoryGuard::isActive());
		self::assertSame([], $logger->lines);
	}

	public function testStepAtTheStartThresholdWaitsAboutTenSeconds() : void{
		$worlds = new FakeGuardWorlds([1 => [1, 2, 3]]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(190, self::settings(), 560, 560, $worlds, $logger, $now);
		self::assertTrue(ChunkMemoryGuard::isActive());
		self::assertGreaterThan(5, $worlds->scans, "it scans about once per second");
		self::assertSame([], $worlds->unloaded, "after 9.5 s nothing is unloaded yet (grace 9.64 s at 56%)");
		self::runTicks(40, self::settings(), 560, 560, $worlds, $logger, $now);
		self::assertSame(["1:1", "1:2", "1:3"], $worlds->unloaded, "oldest first, within about 10-11 s");
		self::assertSame(3, ChunkMemoryGuard::getUnloadedCount());
	}

	public function testStepNearTheEmergencyLevelUnloadsAfterOneToTwoSeconds() : void{
		$worlds = new FakeGuardWorlds([1 => [1], 2 => [5]]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(20, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame([], $worlds->unloaded, "one scan only: never on the first sight");
		self::runTicks(2, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame(["1:1", "2:5"], $worlds->unloaded);
	}

	public function testStepSparesChunksThatComeBackIntoUse() : void{
		$worlds = new FakeGuardWorlds([1 => [1, 2]]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(15, self::settings(), 600, 850, $worlds, $logger, $now);
		$worlds->inUse[1][2] = true; // a player came back before the next scan
		self::runTicks(30, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame(["1:1"], $worlds->unloaded);
	}

	public function testStepLeavesRefusedChunksAloneForThirtySeconds() : void{
		$worlds = new FakeGuardWorlds([1 => [1]]);
		$worlds->refuse[1][1] = true;
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(40, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame(1, $worlds->attempts, "tried once");
		self::assertSame(1, ChunkMemoryGuard::getRefusedCount());
		self::runTicks(500, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame(1, $worlds->attempts, "not tried again within 30 s");
		self::assertArrayHasKey(1, $worlds->lastSkip[1] ?? [], "the scan does not even look at it");
		self::runTicks(200, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame(2, $worlds->attempts, "tried again after 30 s");
	}

	public function testStepForgetsEverythingWhenMemoryIsFineAgain() : void{
		$worlds = new FakeGuardWorlds([1 => [1]]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(15, self::settings(), 600, 850, $worlds, $logger, $now);
		self::runTicks(1, self::settings(), 400, 450, $worlds, $logger, $now);
		self::assertFalse(ChunkMemoryGuard::isActive());
		self::runTicks(15, self::settings(), 600, 850, $worlds, $logger, $now);
		self::assertSame([], $worlds->unloaded, "the chunk's unused time started over");
	}

	public function testOneWarningPerEpisodeThenAnHourlyNotice() : void{
		$s = self::settings();
		$worlds = new FakeGuardWorlds([1 => [1, 2, 3]]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(25, $s, 600, 850, $worlds, $logger, $now);
		self::assertSame([["warning", "pocketmine.fenix.world.memoryGuard 3"]], $logger->lines, "one warning, when chunks are first unloaded early");

		for($minute = 1; $minute < 60; $minute++){
			$worlds->add(1, 100 + $minute);
			$now += 58; // + 1.25 s of ticks: still under an hour after 59 rounds
			self::runTicks(25, $s, 600, 850, $worlds, $logger, $now);
		}
		self::assertCount(1, $logger->lines, "nothing more within the hour");
		$worlds->add(1, 500);
		$now += 120;
		self::runTicks(25, $s, 600, 850, $worlds, $logger, $now);
		self::assertCount(2, $logger->lines);
		self::assertSame("notice", $logger->lines[1][0], "after an hour: a notice...");
		self::assertMatchesRegularExpression('/^pocketmine\.fenix\.world\.memoryGuardStill (59|60)$/', $logger->lines[1][1], "...with what was unloaded since the warning");

		// memory hovering around the thresholds: in and out every few seconds is the same episode, so nothing is logged
		// until the next hourly notice
		for($i = 0; $i < 300; $i++){
			self::runTicks(1, $s, 400, 450, $worlds, $logger, $now);
			$now += 8;
			$worlds->add(1, 1000 + $i);
			self::runTicks(45, $s, 600, 850, $worlds, $logger, $now);
		}
		self::assertCount(2, $logger->lines, "no message each time it went in and out");
		$worlds->add(1, 5000);
		$now += 600;
		self::runTicks(45, $s, 600, 850, $worlds, $logger, $now);
		self::assertSame("notice", $logger->lines[2][0]);
		self::assertMatchesRegularExpression('/^pocketmine\.fenix\.world\.memoryGuardStill 30[0-2]$/', $logger->lines[2][1], "...counting all of it");

		// memory fine for more than ten minutes, then high again: a new episode, a new warning
		self::runTicks(1, $s, 400, 450, $worlds, $logger, $now);
		$now += 700;
		$worlds->add(1, 7000);
		self::runTicks(45, $s, 600, 850, $worlds, $logger, $now);
		self::assertSame(["warning", "pocketmine.fenix.world.memoryGuard 1"], $logger->lines[3]);
		self::assertCount(4, $logger->lines);
	}

	public function testNoMessageWhenThereIsNothingToUnload() : void{
		$worlds = new FakeGuardWorlds([1 => []]);
		$logger = new RecordingLogger();
		$now = 1000.0;
		self::runTicks(400, self::settings(), 700, 900, $worlds, $logger, $now);
		self::assertTrue(ChunkMemoryGuard::isActive());
		self::assertSame([], $logger->lines, "memory outside chunks is high: the guard cannot help, so it says nothing");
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

/**
 * Loaded worlds for ChunkMemoryGuard::step(): every chunk listed is loaded and unloadable unless marked in use.
 */
final class FakeGuardWorlds implements ChunkMemoryGuardWorlds{
	public int $scans = 0;
	public int $attempts = 0;
	/** @var string[] "world:hash" in the order they were unloaded */
	public array $unloaded = [];
	/** @var bool[][] world id => hash => true */
	public array $inUse = [];
	/** @var bool[][] world id => hash => true: a plugin cancels their unload */
	public array $refuse = [];
	/** @var int[][] */
	public array $lastSkip = [];

	/**
	 * @param int[][] $chunks world id => hashes in load order
	 * @phpstan-param array<int, list<int>> $chunks
	 */
	public function __construct(
		private array $chunks
	){}

	public function add(int $worldId, int $hash) : void{
		$this->chunks[$worldId][] = $hash;
	}

	public function findUnloadable(array $skip) : array{
		$this->scans++;
		$this->lastSkip = $skip;
		$result = [];
		foreach($this->chunks as $worldId => $hashes){
			$result[$worldId] = [];
			foreach($hashes as $hash){
				if(!isset($skip[$worldId][$hash]) && !isset($this->inUse[$worldId][$hash])){
					$result[$worldId][] = $hash;
				}
			}
		}
		return $result;
	}

	public function unload(int $worldId, int $chunkHash) : int{
		if(!isset($this->chunks[$worldId]) || !in_array($chunkHash, $this->chunks[$worldId], true) || isset($this->inUse[$worldId][$chunkHash])){
			return ChunkMemoryGuard::RESULT_SKIPPED;
		}
		$this->attempts++;
		if(isset($this->refuse[$worldId][$chunkHash])){
			return ChunkMemoryGuard::RESULT_REFUSED;
		}
		$this->chunks[$worldId] = array_values(array_filter($this->chunks[$worldId], fn(int $h) : bool => $h !== $chunkHash));
		$this->unloaded[] = "$worldId:$chunkHash";
		return ChunkMemoryGuard::RESULT_UNLOADED;
	}
}

final class RecordingLogger extends \SimpleLogger{
	/**
	 * @var string[][] [level, message]
	 * @phpstan-var list<array{0: string, 1: string}>
	 */
	public array $lines = [];

	public function log($level, $message){
		if($level !== \LogLevel::DEBUG){
			$this->lines[] = [is_string($level) ? $level : "?", is_string($message) ? $message : "?"];
		}
	}
}
