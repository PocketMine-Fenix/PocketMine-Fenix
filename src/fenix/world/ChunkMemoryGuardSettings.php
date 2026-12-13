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

use pocketmine\ServerConfigGroup;
use pocketmine\YmlServerProperties;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function strtolower;
use function trim;

/**
 * The `memory.chunk-memory-guard` settings of pocketmine.yml (or `--memory.chunk-memory-guard.enabled=false` and the
 * like on the command line). Servers created before the setting existed do not have the keys: the defaults apply.
 */
final class ChunkMemoryGuardSettings{
	public const CONFIG_ENABLED = YmlServerProperties::MEMORY_CHUNK_MEMORY_GUARD_ENABLED;
	public const CONFIG_START_PERCENT = YmlServerProperties::MEMORY_CHUNK_MEMORY_GUARD_START_PERCENT;
	public const CONFIG_STOP_PERCENT = YmlServerProperties::MEMORY_CHUNK_MEMORY_GUARD_STOP_PERCENT;

	public const DEFAULT_START_PERCENT = 55;
	public const DEFAULT_STOP_PERCENT = 50;
	/** Accepted ranges. stop-percent must also be lower than start-percent. */
	public const MIN_START_PERCENT = 10;
	public const MAX_START_PERCENT = 95;
	public const MIN_STOP_PERCENT = 5;

	/**
	 * @param string[] $problems values that were not understood and were replaced by the default (for the log)
	 * @phpstan-param list<string> $problems
	 */
	public function __construct(
		public readonly bool $enabled,
		public readonly float $startFraction,
		public readonly float $stopFraction,
		public readonly array $problems = []
	){}

	public static function defaults() : self{
		return new self(true, self::DEFAULT_START_PERCENT / 100, self::DEFAULT_STOP_PERCENT / 100);
	}

	public static function fromConfig(ServerConfigGroup $config) : self{
		return self::parse(
			$config->getProperty(self::CONFIG_ENABLED, true),
			$config->getProperty(self::CONFIG_START_PERCENT, self::DEFAULT_START_PERCENT),
			$config->getProperty(self::CONFIG_STOP_PERCENT, self::DEFAULT_STOP_PERCENT)
		);
	}

	/**
	 * Values come from YAML (bool, int, float) or from the command line (always strings). Anything not understood or
	 * out of range falls back to the default and is reported in $problems.
	 */
	public static function parse(mixed $enabled, mixed $startPercent, mixed $stopPercent) : self{
		$problems = [];

		$on = self::parseBool($enabled);
		if($on === null){
			$problems[] = self::CONFIG_ENABLED;
			$on = true;
		}

		$start = self::parseNumber($startPercent);
		if($start === null || $start < self::MIN_START_PERCENT || $start > self::MAX_START_PERCENT){
			$problems[] = self::CONFIG_START_PERCENT;
			$start = (float) self::DEFAULT_START_PERCENT;
		}

		$stop = self::parseNumber($stopPercent);
		if($stop === null || $stop < self::MIN_STOP_PERCENT || $stop >= $start){
			$problems[] = self::CONFIG_STOP_PERCENT;
			// keep the default gap below whatever start is used
			$stop = $start - (self::DEFAULT_START_PERCENT - self::DEFAULT_STOP_PERCENT);
		}

		return new self($on, $start / 100, $stop / 100, $problems);
	}

	private static function parseBool(mixed $value) : ?bool{
		if(is_bool($value)){
			return $value;
		}
		if(is_int($value)){
			return $value !== 0;
		}
		if(is_string($value)){
			return match(strtolower(trim($value))){
				"1", "true", "on", "yes" => true,
				"0", "false", "off", "no" => false,
				default => null,
			};
		}
		return null;
	}

	private static function parseNumber(mixed $value) : ?float{
		$number = null;
		if(is_int($value) || is_float($value)){
			$number = (float) $value;
		}elseif(is_string($value) && is_numeric(trim($value))){
			$number = (float) trim($value);
		}
		// YAML accepts .nan and .inf, which would pass every range check
		return $number !== null && is_finite($number) ? $number : null;
	}
}
