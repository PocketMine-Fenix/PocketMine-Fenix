<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\console;

use PHPUnit\Framework\TestCase;
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function array_keys;
use function basename;
use function glob;
use function is_array;
use function parse_ini_file;
use function preg_match_all;
use function sort;
use function str_starts_with;
use const INI_SCANNER_RAW;

final class FenixTranslationsTest extends TestCase{

	/**
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private static function parse(string $file) : array{
		$strings = parse_ini_file($file, false, INI_SCANNER_RAW);
		self::assertIsArray($strings, "Failed to parse $file");
		$result = [];
		foreach(Utils::stringifyKeys($strings) as $key => $value){
			self::assertIsString($value);
			$result[$key] = $value;
		}
		return $result;
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private static function placeholders(string $text) : array{
		preg_match_all('/{%(.+?)}/', $text, $matches);
		$names = $matches[1];
		sort($names);
		return $names;
	}

	/**
	 * @phpstan-return \Generator<string, array{string}, void, void>
	 */
	public static function languageFileProvider() : \Generator{
		$files = glob(Path::join(FenixLanguage::getDefaultDirectory(), "*.ini"));
		self::assertTrue(is_array($files));
		foreach($files as $file){
			if(basename($file) !== FenixLanguage::FALLBACK_LANGUAGE . ".ini"){
				yield basename($file) => [$file];
			}
		}
	}

	public function testEnglishKeysArePrefixed() : void{
		$eng = self::parse(Path::join(FenixLanguage::getDefaultDirectory(), "eng.ini"));
		self::assertNotEmpty($eng);
		foreach(array_keys($eng) as $key){
			//keys without the "pocketmine." prefix would be sent untranslated to clients, see verify-translations.php
			self::assertTrue(str_starts_with($key, "pocketmine.fenix."), "Key $key must start with pocketmine.fenix.");
		}
	}

	/**
	 * Spanish is a first-class language for PocketMine-Fenix, so it must be complete.
	 */
	public function testSpanishIsComplete() : void{
		$eng = self::parse(Path::join(FenixLanguage::getDefaultDirectory(), "eng.ini"));
		$spa = self::parse(Path::join(FenixLanguage::getDefaultDirectory(), "spa.ini"));
		foreach(array_keys($eng) as $key){
			self::assertArrayHasKey($key, $spa, "spa.ini is missing $key");
		}
	}

	/**
	 * @dataProvider languageFileProvider
	 */
	public function testTranslationMatchesEnglish(string $file) : void{
		$eng = self::parse(Path::join(FenixLanguage::getDefaultDirectory(), "eng.ini"));
		foreach(Utils::stringifyKeys(self::parse($file)) as $key => $value){
			self::assertArrayHasKey($key, $eng, basename($file) . " has $key, which does not exist in eng.ini");
			self::assertSame(self::placeholders($eng[$key]), self::placeholders($value), basename($file) . ": placeholders of $key differ from eng.ini");
		}
	}

	public function testFallbackAndParameters() : void{
		$lang = new FenixLanguage("xyz"); //unknown language falls back to English
		self::assertSame("+3 more", $lang->get("pocketmine.fenix.ready.more", ["count" => 3]));
		self::assertFalse($lang->hasOwn("pocketmine.fenix.ready.more"));
		self::assertSame("no.such.key", $lang->get("no.such.key"));

		$spa = new FenixLanguage("spa");
		self::assertTrue($spa->hasOwn("pocketmine.fenix.ready.more"));
		self::assertSame("y 3 más", $spa->get("pocketmine.fenix.ready.more", ["count" => 3]));
	}
}
