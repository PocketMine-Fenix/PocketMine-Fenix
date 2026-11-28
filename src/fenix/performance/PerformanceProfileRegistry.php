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

use Symfony\Component\Filesystem\Path;
use function array_keys;
use function array_search;
use function basename;
use function glob;
use function is_array;
use function sort;
use function strtolower;
use function trim;
use function usort;
use function yaml_parse_file;
use const PHP_INT_MAX;

/**
 * The profiles shipped with Fenix. They live in resources/fenix/performance-profiles so that every update brings the
 * latest tuning without touching the owner's own files.
 */
final class PerformanceProfileRegistry{
	/** Order in which profiles are listed (lightest load first). */
	public const BUILTIN = ["lobby", "minigames", "survival", "low-resources"];

	private static ?self $default = null;

	/**
	 * @var PerformanceProfile[]
	 * @phpstan-var array<string, PerformanceProfile>
	 */
	private array $profiles = [];

	/**
	 * @param PerformanceProfile[] $profiles
	 * @phpstan-param list<PerformanceProfile> $profiles
	 */
	public function __construct(array $profiles){
		foreach($profiles as $profile){
			$this->profiles[$profile->getName()] = $profile;
		}
	}

	public static function getDefault() : self{
		return self::$default ??= self::loadDirectory(Path::join(\pocketmine\RESOURCE_PATH, "fenix", "performance-profiles"));
	}

	public static function loadDirectory(string $directory) : self{
		$profiles = [];
		$files = glob(Path::join($directory, "*.yml"));
		if($files === false){
			$files = [];
		}
		sort($files);
		foreach($files as $file){
			$name = basename($file, ".yml");
			$data = yaml_parse_file($file);
			if(!is_array($data)){
				throw new \InvalidArgumentException("Performance profile $file is not valid YAML");
			}
			$profiles[] = PerformanceProfile::fromArray($name, $data);
		}
		usort($profiles, function(PerformanceProfile $a, PerformanceProfile $b) : int{
			$ia = array_search($a->getName(), self::BUILTIN, true);
			$ib = array_search($b->getName(), self::BUILTIN, true);
			return [$ia === false ? PHP_INT_MAX : $ia, $a->getName()] <=> [$ib === false ? PHP_INT_MAX : $ib, $b->getName()];
		});
		return new self($profiles);
	}

	public function get(string $name) : ?PerformanceProfile{
		return $this->profiles[strtolower(trim($name))] ?? null;
	}

	/**
	 * @return PerformanceProfile[]
	 * @phpstan-return array<string, PerformanceProfile>
	 */
	public function getAll() : array{ return $this->profiles; }

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getNames() : array{ return array_keys($this->profiles); }
}
