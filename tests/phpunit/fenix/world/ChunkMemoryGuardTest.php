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
use const PHP_INT_MAX;

class ChunkMemoryGuardTest extends TestCase{
	private const MB = 1048576;

	protected function tearDown() : void{
		ChunkMemoryGuard::reset();
	}

	public function testStartsAtTheThresholdAndStopsWithAGap() : void{
		$limit = 1024 * self::MB;
		self::assertFalse(ChunkMemoryGuard::shouldBeActive(false, 540 * self::MB, $limit), "below 55% nothing changes");
		self::assertTrue(ChunkMemoryGuard::shouldBeActive(false, 600 * self::MB, $limit), "at 55% it starts");
		self::assertTrue(ChunkMemoryGuard::shouldBeActive(true, 540 * self::MB, $limit), "between 50% and 55% it keeps going");
		self::assertFalse(ChunkMemoryGuard::shouldBeActive(true, 500 * self::MB, $limit), "below 50% it stops");
	}

	public function testNoLimitMeansNeverActive() : void{
		self::assertFalse(ChunkMemoryGuard::shouldBeActive(false, PHP_INT_MAX, 0));
		self::assertFalse(ChunkMemoryGuard::shouldBeActive(true, PHP_INT_MAX, 0));
	}

	public function testBudgetGrowsWithPressure() : void{
		$limit = 1000 * self::MB;
		self::assertSame(ChunkMemoryGuard::MIN_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds(500 * self::MB, $limit));
		self::assertSame(ChunkMemoryGuard::MIN_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds(550 * self::MB, $limit));
		self::assertEqualsWithDelta(27.5, ChunkMemoryGuard::budgetMilliseconds(625 * self::MB, $limit), 0.01);
		self::assertSame(ChunkMemoryGuard::MAX_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds(700 * self::MB, $limit));
		self::assertSame(ChunkMemoryGuard::MAX_MS_PER_TICK, ChunkMemoryGuard::budgetMilliseconds(990 * self::MB, $limit));
		self::assertSame(0.0, ChunkMemoryGuard::budgetMilliseconds(990 * self::MB, 0));
	}

	public function testMemoryLimitParsing() : void{
		self::assertSame(1024 * self::MB, ChunkMemoryGuard::memoryLimitBytes("1024M"));
		self::assertSame(2 * 1024 * self::MB, ChunkMemoryGuard::memoryLimitBytes("2G"));
		self::assertSame(512 * 1024, ChunkMemoryGuard::memoryLimitBytes("512k"));
		self::assertSame(123456, ChunkMemoryGuard::memoryLimitBytes("123456"));
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes("-1"), "-1 is unlimited (memory.main-hard-limit: 0)");
		self::assertSame(0, ChunkMemoryGuard::memoryLimitBytes("nonsense"));
	}
}
