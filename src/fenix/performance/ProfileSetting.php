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

use function array_map;
use function array_values;
use function get_debug_type;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function sort;
use function strtolower;
use function trim;

/**
 * One override inside a performance profile: "set <key> in <file> to <value>, because <reason>".
 */
final class ProfileSetting{
	public const FILE_POCKETMINE_YML = "pocketmine.yml";
	public const FILE_SERVER_PROPERTIES = "server.properties";

	/**
	 * @param string[] $reasons language code (eng, spa) => one-line explanation
	 * @phpstan-param array<string, string> $reasons
	 */
	public function __construct(
		private string $file,
		private string $key,
		private mixed $value,
		private array $reasons
	){
		if($file !== self::FILE_POCKETMINE_YML && $file !== self::FILE_SERVER_PROPERTIES){
			throw new \InvalidArgumentException("Unknown settings file \"$file\"");
		}
		if($key === ""){
			throw new \InvalidArgumentException("Setting key cannot be empty");
		}
	}

	public function getFile() : string{ return $this->file; }

	public function getKey() : string{ return $this->key; }

	public function getValue() : mixed{ return $this->value; }

	/** Unique id of the setting across both files, e.g. "server.properties:view-distance". */
	public function getId() : string{ return $this->file . ":" . $this->key; }

	public function getReason(string $lang) : string{
		return $this->reasons[$lang] ?? $this->reasons[Messages::FALLBACK_LANG] ?? "";
	}

	/** Human readable value, as it would be written in the file. */
	public function getDisplayValue() : string{
		return self::display($this->value);
	}

	public static function display(mixed $value) : string{
		if($value === null){
			return "(empty)";
		}
		if(is_bool($value)){
			return $value ? "true" : "false";
		}
		if(is_array($value)){
			return "[" . implode(", ", array_map(fn(mixed $v) : string => self::display($v), $value)) . "]";
		}
		return is_scalar($value) ? (string) $value : get_debug_type($value);
	}

	/**
	 * Loose comparison used to decide whether the owner still has the shipped default: "on", true and "true" are
	 * the same, 16 and "16" are the same, lists are compared as sets.
	 */
	public static function sameValue(mixed $a, mixed $b) : bool{
		return self::normalize($a) === self::normalize($b);
	}

	private static function normalize(mixed $value) : string{
		if(is_array($value)){
			$items = array_map(fn(mixed $v) : string => self::normalize($v), array_values($value));
			sort($items);
			return "[" . implode(",", $items) . "]";
		}
		if($value === null){
			return "null";
		}
		if(is_bool($value)){
			return $value ? "true" : "false";
		}
		if(is_string($value)){
			$lower = strtolower(trim($value));
			return match($lower){
				"on", "yes", "true" => "true",
				"off", "no", "false" => "false",
				"" => "null",
				default => is_numeric($lower) ? (string) (0 + $lower) : $lower
			};
		}
		if(is_int($value) || is_float($value)){
			return (string) $value;
		}
		return get_debug_type($value);
	}
}
