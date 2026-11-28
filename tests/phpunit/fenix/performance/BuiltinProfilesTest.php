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
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function explode;
use function parse_ini_file;
use function str_starts_with;
use function strlen;
use function substr;
use function yaml_parse_file;
use const INI_SCANNER_RAW;

/**
 * Guards the profile data files shipped in resources/fenix/performance-profiles.
 */
class BuiltinProfilesTest extends TestCase{

	public function testAllBuiltinProfilesExist() : void{
		self::assertSame(PerformanceProfileRegistry::BUILTIN, PerformanceProfileRegistry::getDefault()->getNames());
	}

	public function testEverySettingIsARealSettingWithBothLanguages() : void{
		$shipped = yaml_parse_file(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"));
		self::assertIsArray($shipped);
		foreach(PerformanceProfileRegistry::getDefault()->getAll() as $profile){
			self::assertNotSame("", $profile->getDescription("eng"));
			self::assertNotSame($profile->getDescription("eng"), $profile->getDescription("spa"), $profile->getName() . " needs a Spanish description");
			self::assertNotEmpty($profile->getSettings());
			foreach($profile->getSettings() as $setting){
				$id = $profile->getName() . " " . $setting->getId();
				if($setting->getFile() === ProfileSetting::FILE_POCKETMINE_YML){
					$value = $shipped;
					foreach(explode(".", $setting->getKey(), 16) as $part){
						self::assertIsArray($value, $id);
						self::assertArrayHasKey($part, $value, "$id is not a pocketmine.yml setting");
						$value = $value[$part];
					}
				}else{
					self::assertArrayHasKey($setting->getKey(), ProfileOverlay::SERVER_PROPERTIES_DEFAULTS, "$id needs a default in ProfileOverlay::SERVER_PROPERTIES_DEFAULTS");
				}
				self::assertNotSame("", $setting->getReason("eng"), $id);
				self::assertNotSame($setting->getReason("eng"), $setting->getReason("spa"), "$id needs a Spanish reason");
			}
		}
	}

	public function testEveryMessageHasBothLanguages() : void{
		$english = parse_ini_file(Path::join(\pocketmine\RESOURCE_PATH, "fenix-translations", "eng.ini"), false, INI_SCANNER_RAW);
		self::assertIsArray($english);
		$count = 0;
		foreach(array_keys($english) as $fullKey){
			$fullKey = (string) $fullKey;
			if(!str_starts_with($fullKey, Messages::KEY_PREFIX)){
				continue;
			}
			$key = substr($fullKey, strlen(Messages::KEY_PREFIX));
			self::assertTrue(Messages::has("spa", $key), "$fullKey has no Spanish text");
			$count++;
		}
		self::assertGreaterThan(50, $count);
		self::assertSame("Sugerencias:", Messages::get("spa", "diag.suggestions"));
		self::assertStringContainsString("\n", Messages::get("eng", "cmd.help"));
		self::assertSame("Seconds must be a number between 5 and 300.", Messages::get("eng", "diag.badSeconds", "5", "300"));
	}

	public function testBrokenProfileIsRejected() : void{
		$this->expectException(\InvalidArgumentException::class);
		PerformanceProfile::fromArray("broken", [
			"description" => ["eng" => "Only English"],
		]);
	}
}
