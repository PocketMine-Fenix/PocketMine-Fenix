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

class TimingsHostTest extends TestCase{

	public function testRetiredHostsAreReplaced() : void{
		self::assertTrue(TimingsHost::isRetired("timings.pmmp.io"));
		self::assertTrue(TimingsHost::isRetired(" Timings.PMMP.io "));
		self::assertSame(TimingsHost::DEFAULT_HOST, TimingsHost::resolve("timings.pmmp.io"));
	}

	public function testEmptyHostMeansUploadsDisabled() : void{
		self::assertFalse(TimingsHost::isRetired(""));
		self::assertTrue(TimingsHost::isDisabled(" "));
		self::assertSame("", TimingsHost::resolve(""), "an empty host is never replaced by a default");
	}

	public function testWorkingHostsAreKept() : void{
		self::assertFalse(TimingsHost::isRetired(TimingsHost::DEFAULT_HOST));
		self::assertSame("timings.example.org", TimingsHost::resolve("timings.example.org"));
	}
}
