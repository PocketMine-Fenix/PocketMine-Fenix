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

use pocketmine\fenix\lang\FenixLanguage;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtr;
use function trim;

/**
 * English / Spanish texts of the performance tools. They live in resources/fenix-translations/*.ini under
 * "pocketmine.fenix.performance.*" (see FenixLanguage). Placeholders are {%0}, {%1}...; "\n" in the file is a line
 * break.
 */
final class Messages{
	public const FALLBACK_LANG = FenixLanguage::FALLBACK_LANGUAGE;
	public const KEY_PREFIX = "pocketmine.fenix.performance.";

	/**
	 * @var FenixLanguage[]
	 * @phpstan-var array<string, FenixLanguage>
	 */
	private static array $languages = [];

	private function __construct(){
		//NOOP
	}

	/** "spa"/"es"/"es_*" => "spa", anything else => "eng" (the two languages the texts are written in). */
	public static function langFromCode(string $code) : string{
		$code = strtolower(trim($code));
		return $code === "spa" || $code === "es" || str_starts_with($code, "es_") || str_starts_with($code, "es-") ? "spa" : self::FALLBACK_LANG;
	}

	private static function language(string $lang) : FenixLanguage{
		return self::$languages[$lang] ??= new FenixLanguage($lang);
	}

	public static function get(string $lang, string $key, string ...$params) : string{
		$text = str_replace("\\n", "\n", self::language($lang)->get(self::KEY_PREFIX . $key));
		$map = [];
		foreach($params as $i => $param){
			$map["{%$i}"] = $param;
		}
		// one pass: a parameter that itself contains "{%1}" is not substituted again
		return strtr($text, $map);
	}

	/** Whether the language file of $lang itself defines the text (not the English fallback). */
	public static function has(string $lang, string $key) : bool{
		return self::language($lang)->hasOwn(self::KEY_PREFIX . $key);
	}
}
