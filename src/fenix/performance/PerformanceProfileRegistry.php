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
	 * @param string[]             $errors   files that could not be loaded, with the reason
	 * @phpstan-param list<PerformanceProfile> $profiles
	 * @phpstan-param list<string>             $errors
	 */
	public function __construct(array $profiles, private array $errors = []){
		foreach($profiles as $profile){
			$this->profiles[$profile->getName()] = $profile;
		}
	}

	public static function getDefault() : self{
		return self::$default ??= self::loadDirectory(Path::join(\pocketmine\RESOURCE_PATH, "fenix", "performance-profiles"));
	}

	/**
	 * Loads every profile file of a directory. A broken file is skipped and reported by getErrors(), so one bad file
	 * never stops the server from starting.
	 */
	public static function loadDirectory(string $directory) : self{
		$profiles = [];
		$errors = [];
		$files = glob(Path::join($directory, "*.yml"));
		if($files === false){
			$files = [];
		}
		sort($files);
		foreach($files as $file){
			$name = basename($file, ".yml");
			try{
				$data = @yaml_parse_file($file);
				if(!is_array($data)){
					throw new \InvalidArgumentException("not valid YAML");
				}
				$profiles[] = PerformanceProfile::fromArray($name, $data);
			}catch(\InvalidArgumentException|\ErrorException $e){
				$errors[] = basename($file) . ": " . $e->getMessage();
			}
		}
		usort($profiles, function(PerformanceProfile $a, PerformanceProfile $b) : int{
			$ia = array_search($a->getName(), self::BUILTIN, true);
			$ib = array_search($b->getName(), self::BUILTIN, true);
			return [$ia === false ? PHP_INT_MAX : $ia, $a->getName()] <=> [$ib === false ? PHP_INT_MAX : $ib, $b->getName()];
		});
		return new self($profiles, $errors);
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getErrors() : array{ return $this->errors; }

	/**
	 * @internal for tests
	 */
	public static function reset() : void{
		self::$default = null;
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
