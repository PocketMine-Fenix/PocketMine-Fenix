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

namespace pocketmine\fenix\privacy;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\lang\FenixLanguage;
use Symfony\Component\Filesystem\Path;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function file_get_contents;
use function ini_get;
use function ini_set;
use function strpos;

final class TimezoneFallbackTest extends TestCase{
	private string $timezone;
	private string $iniTimezone;

	protected function setUp() : void{
		$this->timezone = date_default_timezone_get();
		$this->iniTimezone = ini_get("date.timezone");
		TimezoneFallback::reset();
	}

	protected function tearDown() : void{
		TimezoneFallback::reset();
		date_default_timezone_set($this->timezone);
		ini_set("date.timezone", $this->iniTimezone);
	}

	public function testUtcAndOneNotice() : void{
		self::assertNull(TimezoneFallback::getNotice(new FenixLanguage("eng")));
		self::assertTrue(TimezoneFallback::useUtc());
		self::assertSame("UTC", date_default_timezone_get());
		self::assertSame("UTC", ini_get("date.timezone"));
		self::assertTrue(TimezoneFallback::wasUsed());

		$english = TimezoneFallback::getNotice(new FenixLanguage("eng"));
		self::assertNotNull($english);
		self::assertStringContainsString("date.timezone", $english);
		self::assertStringContainsString("does not look it up online", $english);
		self::assertStringNotContainsString("\n", $english);
		$spanish = TimezoneFallback::getNotice(new FenixLanguage("spa"));
		self::assertNotNull($spanish);
		self::assertStringContainsString("date.timezone", $spanish);
		self::assertStringContainsString("no la busca por internet", $spanish);
	}

	public function testUpstreamLookupIsNeverReached() : void{
		$source = file_get_contents(Path::join(__DIR__, "..", "..", "..", "..", "src", "utils", "Timezone.php"));
		self::assertIsString($source);
		$hook = strpos($source, "TimezoneFallback::useUtc()) return; //PocketMine-Fenix");
		$lookup = strpos($source, "ip-api.com/json");
		self::assertNotFalse($hook);
		self::assertNotFalse($lookup);
		self::assertLessThan($lookup, $hook);
	}
}
