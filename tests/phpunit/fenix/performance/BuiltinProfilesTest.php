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
use function bin2hex;
use function copy;
use function explode;
use function file_put_contents;
use function mkdir;
use function parse_ini_file;
use function random_bytes;
use function rmdir;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;
use function var_export;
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
					self::assertNotNull(ProfileKeys::serverPropertiesDefault($setting->getKey()), "$id needs a default in ProfileKeys::ALLOWED");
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

	public function testForbiddenKeysAndValuesAreRejected() : void{
		$make = fn(string $file, string $key, mixed $value) => PerformanceProfile::fromArray("x", [
			"description" => ["eng" => "X", "spa" => "X es"],
			$file => [$key => ["value" => $value, "eng" => "why", "spa" => "por qué"]],
		]);
		foreach([
			["server.properties", "xbox-auth", 0],
			["server.properties", "white-list", 0],
			["pocketmine.yml", "network.enable-encryption", 0],
			["pocketmine.yml", "player.save-player-data", 0],
			["pocketmine.yml", "memory.main-hard-limit", 64],
			["server.properties", "view-distance", 1],
			["server.properties", "view-distance", 64],
			["pocketmine.yml", "settings.async-workers", 0],
			["pocketmine.yml", "chunk-ticking.tick-radius", "3"],
		] as [$file, $key, $value]){
			try{
				$make($file, $key, $value);
				self::fail("$file:$key=" . var_export($value, true) . " must be refused");
			}catch(\InvalidArgumentException){
				//expected
			}
		}
		self::assertCount(1, $make("pocketmine.yml", "settings.async-workers", 1)->getSettings());
	}

	public function testBrokenProfileFileIsSkippedNotFatal() : void{
		$dir = Path::join(sys_get_temp_dir(), "fenix-broken-profiles-" . bin2hex(random_bytes(4)));
		mkdir($dir);
		file_put_contents(Path::join($dir, "broken.yml"), "description: [unclosed\n  eng: : :");
		file_put_contents(Path::join($dir, "evil.yml"), "description: {eng: Evil, spa: Malo}\nserver.properties:\n  xbox-auth: {value: 0, eng: no auth, spa: sin auth}\n");
		copy(Path::join(\pocketmine\RESOURCE_PATH, "fenix", "performance-profiles", "lobby.yml"), Path::join($dir, "lobby.yml"));
		$registry = PerformanceProfileRegistry::loadDirectory($dir);
		self::assertSame(["lobby"], $registry->getNames());
		self::assertCount(2, $registry->getErrors());
		foreach(["broken.yml", "evil.yml", "lobby.yml"] as $f){
			unlink(Path::join($dir, $f));
		}
		rmdir($dir);
	}

	public function testMessagesAreSinglePass() : void{
		self::assertSame("Could not change server.properties: {%0} {%1}", Messages::get("eng", "cmd.profile.writeFailed", "{%0} {%1}"));
	}

	public function testBrokenProfileIsRejected() : void{
		$this->expectException(\InvalidArgumentException::class);
		PerformanceProfile::fromArray("broken", [
			"description" => ["eng" => "Only English"],
		]);
	}
}
