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

use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function array_map;
use function is_file;
use function parse_ini_file;
use function str_replace;
use const INI_SCANNER_RAW;

/**
 * Console strings that exist only in PocketMine-Fenix (startup summary, set-up wizard, installer hints).
 *
 * They live in resources/fenix-translations/ instead of resources/translations/ so that the upstream language files
 * stay untouched and keep merging cleanly. Missing strings fall back to English, then to the key itself.
 * Placeholders use the same {%name} syntax as the upstream language files.
 *
 * @internal
 */
final class FenixLanguage{
	public const FALLBACK_LANGUAGE = "eng";

	/**
	 * @var string[][]
	 * @phpstan-var array<string, array<string, string>>
	 */
	private static array $cache = [];

	/**
	 * @var string[]
	 * @phpstan-var array<string, string>
	 */
	private array $strings;
	/**
	 * @var string[]
	 * @phpstan-var array<string, string>
	 */
	private array $fallback;

	public function __construct(
		private string $langCode,
		private ?string $directory = null
	){
		$this->strings = $this->load($langCode);
		$this->fallback = $langCode === self::FALLBACK_LANGUAGE ? $this->strings : $this->load(self::FALLBACK_LANGUAGE);
	}

	public static function getDefaultDirectory() : string{
		return Path::join(\pocketmine\RESOURCE_PATH, "fenix-translations");
	}

	public function getLangCode() : string{
		return $this->langCode;
	}

	/**
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private function load(string $langCode) : array{
		$file = Path::join($this->directory ?? self::getDefaultDirectory(), $langCode . ".ini");
		if(!isset(self::$cache[$file])){
			$parsed = is_file($file) ? @parse_ini_file($file, false, INI_SCANNER_RAW) : false;
			self::$cache[$file] = $parsed !== false ? array_map('stripcslashes', $parsed) : [];
		}
		return self::$cache[$file];
	}

	/**
	 * Returns whether the selected language itself (not the English fallback) defines this string.
	 */
	public function hasOwn(string $key) : bool{
		return isset($this->strings[$key]);
	}

	/**
	 * @param string[]|int[]|float[] $params
	 * @phpstan-param array<string, string|int|float> $params
	 */
	public function get(string $key, array $params = []) : string{
		$text = $this->strings[$key] ?? $this->fallback[$key] ?? $key;
		foreach(Utils::stringifyKeys($params) as $name => $value){
			$text = str_replace("{%$name}", (string) $value, $text);
		}
		return $text;
	}
}
