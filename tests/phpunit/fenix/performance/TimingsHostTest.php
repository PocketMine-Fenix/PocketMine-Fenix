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

	public function testRetiredHosts() : void{
		self::assertTrue(TimingsHost::isRetired("timings.pmmp.io"));
		self::assertTrue(TimingsHost::isRetired(" Timings.PMMP.io "));
		self::assertFalse(TimingsHost::isRetired(TimingsHost::DEFAULT_HOST));
		self::assertFalse(TimingsHost::isRetired("timings.example.org"));
	}

	public function testEmptyHostMeansUploadsDisabled() : void{
		self::assertTrue(TimingsHost::isDisabled(""));
		self::assertTrue(TimingsHost::isDisabled(" "));
		self::assertFalse(TimingsHost::isDisabled(TimingsHost::DEFAULT_HOST));
	}

	public function testRetiredHostMessageSaysHowToFixIt() : void{
		$text = Messages::get("eng", "timings.hostRetired", "timings.pmmp.io", TimingsHost::DEFAULT_HOST);
		self::assertStringContainsString("nothing was uploaded", $text);
		self::assertStringContainsString("set timings.host to " . TimingsHost::DEFAULT_HOST, $text);
	}
}
