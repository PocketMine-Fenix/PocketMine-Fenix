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

namespace pocketmine\fenix\performance;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\performance\diagnosis\DiagnosisReport;
use pocketmine\fenix\performance\diagnosis\TimingsBreakdown;
use function array_fill;
use function array_replace;
use function array_sum;
use function count;
use function implode;
use function intdiv;

class DiagnosisReportTest extends TestCase{
	private const MS = 1_000_000;

	/**
	 * A 100-tick sample: 10 ms/tick in total, 4 of them random ticking, 3 entities, 1 a plugin task.
	 *
	 * @return array<int, array{parent: int|null, name: string, group: string, total: float, count: int, peak: int}>
	 */
	private static function records(int $pluginMs = 1, int $savePeakMs = 20) : array{
		$r = fn(?int $parent, string $name, float $totalMs, int $count = 100, string $group = "Minecraft", float $peakMs = 1) => [
			"parent" => $parent, "name" => $name, "group" => $group, "total" => $totalMs * self::MS, "count" => $count, "peak" => (int) ($peakMs * self::MS),
		];
		return [
			1 => $r(null, "Full Server Tick", 1000 + ($pluginMs - 1) * 100, 100, peakMs: 40),
			2 => $r(1, "Server Tick Update Cycle", 990 + ($pluginMs - 1) * 100),
			3 => $r(2, "Worlds - World Tick", 800),
			4 => $r(3, "world - World Tick", 800),
			5 => $r(4, "Worlds - Random Chunk Updates", 400),
			6 => $r(5, "world - Random Chunk Updates", 400),
			7 => $r(4, "Worlds - Entity Tick", 300),
			8 => $r(7, "Entity Tick - Zombie", 250),
			9 => $r(2, "Scheduler - Sync Tasks", 100 * $pluginMs),
			10 => $r(9, "Task: Lagger(interval:1)", 100 * $pluginMs, group: "Lagger v1.0.0"),
			11 => $r(2, "Worlds - Data Save", 20, 1, peakMs: $savePeakMs),
		];
	}

	public function testBreakdownAttributesSelfTimeOnce() : void{
		$b = new TimingsBreakdown(self::records());
		self::assertSame(100, $b->getTicks());
		self::assertEqualsWithDelta(10.0, $b->getAverageTickMs(), 0.001);
		$cat = $b->getCategoryMsPerTick();
		self::assertEqualsWithDelta(4.0, $cat[TimingsBreakdown::CAT_RANDOM_TICK], 0.001);
		self::assertEqualsWithDelta(3.0, $cat[TimingsBreakdown::CAT_ENTITIES], 0.001);
		self::assertEqualsWithDelta(1.0, $cat[TimingsBreakdown::CAT_WORLD], 0.001);
		self::assertEqualsWithDelta(1.0, $cat[TimingsBreakdown::CAT_PLUGINS], 0.001);
		self::assertEqualsWithDelta(0.2, $cat[TimingsBreakdown::CAT_SAVE], 0.001);
		self::assertEqualsWithDelta(10.0, array_sum($cat), 0.001, "categories must add up to the full tick");
		self::assertEqualsWithDelta(1.0, $b->getPluginMsPerTick()["Lagger v1.0.0"], 0.001);
	}

	public function testBaselineIsSubtracted() : void{
		$baseline = [];
		foreach(self::records() as $id => $record){
			$baseline[$id] = ["total" => $record["total"] / 2, "count" => intdiv($record["count"], 2), "peak" => $record["peak"]];
		}
		$b = new TimingsBreakdown(self::records(savePeakMs: 250), array_replace($baseline, [11 => ["total" => 0.0, "count" => 0, "peak" => 250 * self::MS]]));
		self::assertSame(50, $b->getTicks());
		self::assertSame(0.0, $b->getCategoryPeakMs(TimingsBreakdown::CAT_SAVE), "a peak from before the check is not part of it");
		$after = new TimingsBreakdown(self::records(savePeakMs: 300), [11 => ["total" => 0.0, "count" => 0, "peak" => 250 * self::MS]]);
		self::assertSame(300.0, $after->getCategoryPeakMs(TimingsBreakdown::CAT_SAVE));
		// counts never go below zero, e.g. after /timings reset
		$reset = new TimingsBreakdown(self::records(), [2 => ["total" => 1e12, "count" => 1000, "peak" => 0]]);
		self::assertSame(0, $reset->getTicks());
		self::assertEqualsWithDelta(10.0, $b->getAverageTickMs(), 0.001);
	}

	/**
	 * @param float[]                        $ticks
	 * @param array<string, int|bool|string> $settings
	 */
	private static function report(TimingsBreakdown $b, array $ticks, int $items = 0, ?string $profile = null, array $settings = []) : DiagnosisReport{
		return new DiagnosisReport(
			$b,
			$ticks,
			count($ticks) / 20,
			[["name" => "world", "chunks" => 900, "ticking" => 100, "entities" => 50 + $items, "items" => $items, "players" => 4, "types" => ["Zombie" => 50, "ItemEntity" => $items]]],
			["main" => 300.0, "limit" => 1024.0, "process" => null, "workers" => 4, "queued" => 0.0],
			$settings + ["view-distance" => 16, "chunk-ticking.tick-radius" => 3, "chunk-ticking.blocks-per-subchunk-per-tick" => 3, "ticks-per.autosave" => 6000, "network.async-compression" => true, "network.compression-level" => 4],
			$profile,
			false
		);
	}

	public function testHealthyServerGetsNoAlarmistAdvice() : void{
		$report = self::report(new TimingsBreakdown(self::records()), array_fill(0, 600, 10.0), profile: "survival");
		self::assertSame(DiagnosisReport::VERDICT_HEALTHY, $report->getVerdict());
		self::assertSame(["sug.randomTick", "sug.entities"], $report->getSuggestionKeys());
	}

	public function testSlowPluginAndSaveSpikeAreNamed() : void{
		$ticks = array_fill(0, 600, 20.0);
		$ticks[10] = 260.0;
		$report = self::report(new TimingsBreakdown(self::records(pluginMs: 10, savePeakMs: 250)), $ticks, items: 800);
		self::assertSame(DiagnosisReport::VERDICT_SPIKY, $report->getVerdict());
		$keys = $report->getSuggestionKeys();
		self::assertContains("sug.plugin", $keys);
		self::assertContains("sug.save", $keys);
		self::assertContains("sug.items", $keys);
		self::assertContains("sug.profileChoice", $keys);
		$text = implode("\n", $report->render("eng"));
		self::assertStringContainsString("Lagger v1.0.0", $text);
		self::assertStringContainsString("ticks-per.autosave", $text);
		self::assertStringContainsString("/perf profile survival", $text);
		self::assertStringContainsString("/perf profile lobby", $text);
		$spanish = implode("\n", $report->render("spa"));
		self::assertStringContainsString("Sugerencias", $spanish);
	}

	public function testLaggingServer() : void{
		$report = self::report(new TimingsBreakdown(self::records()), array_fill(0, 500, 70.0));
		$report2 = new DiagnosisReport(new TimingsBreakdown(self::records()), array_fill(0, 500, 70.0), 35.0, [], ["main" => 1.0, "limit" => 0.0, "process" => null, "workers" => 1, "queued" => 0.0], [], null, true);
		self::assertContains("sug.profileLow", $report2->getSuggestionKeys());
		self::assertSame(DiagnosisReport::VERDICT_LAGGING, $report2->getVerdict());
		self::assertSame(DiagnosisReport::VERDICT_BUSY, $report->getVerdict());
	}
}
