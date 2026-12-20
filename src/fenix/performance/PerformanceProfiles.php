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

use pocketmine\player\GameMode;
use pocketmine\utils\Config;
use pocketmine\utils\Utils;
use function ceil;
use function file_get_contents;
use function in_array;
use function intdiv;
use function is_numeric;
use function is_scalar;
use function is_string;
use function max;
use function min;
use function preg_match;
use function strtolower;
use function trim;
use const PHP_INT_MAX;

/**
 * Public entry point for choosing a performance profile, used by the first-run wizard
 * (FenixSetupWizard::askPerformanceProfile()), the /performance command and plugins. Selecting a profile only writes `performance-profile=<name>` to server.properties;
 * the values themselves are applied in memory at startup by ProfileOverlay.
 *
 * Wizard example (the wizard already holds the server.properties Config of a new server):
 *
 *   $suggested = PerformanceProfiles::recommend($gameMode, $maxPlayers);  // RAM and cores are detected when not given
 *   foreach(PerformanceProfiles::getAll() as $name => $profile){
 *       echo " $name => " . $profile->getDescription($langCode) . PHP_EOL;   // $langCode = "eng" or "spa"
 *   }
 *   PerformanceProfiles::select($config, $answer);                         // "" or "none" = no profile
 *   $config->save();
 */
final class PerformanceProfiles{

	private function __construct(){
		//NOOP
	}

	/**
	 * @return PerformanceProfile[]
	 * @phpstan-return array<string, PerformanceProfile>
	 */
	public static function getAll() : array{
		return PerformanceProfileRegistry::getDefault()->getAll();
	}

	public static function get(string $name) : ?PerformanceProfile{
		return PerformanceProfileRegistry::getDefault()->get($name);
	}

	/**
	 * Suggests a profile for a new server, as the default answer of a question the owner still answers: only the owner
	 * knows whether crops must grow. Small machines get "low-resources"; otherwise adventure mode suggests a lobby or
	 * minigames, anything else "survival".
	 *
	 * @param int|null $totalRamMb RAM of the machine (or container) in MB; detected when null (Linux only)
	 * @param int|null $cores      CPU cores; detected when null
	 */
	public static function recommend(GameMode $gameMode, int $maxPlayers, ?int $totalRamMb = null, ?int $cores = null) : string{
		if(self::isLowResourceMachine($totalRamMb, $cores)){
			return "low-resources";
		}
		if($gameMode === GameMode::ADVENTURE){
			return $maxPlayers >= 50 ? "lobby" : "minigames";
		}
		return "survival";
	}

	/**
	 * Selects a profile in a server.properties Config (the caller saves it). Null, "" or "none" removes the selection,
	 * which reverts the server to its own values on the next start.
	 *
	 * @throws \InvalidArgumentException if the profile does not exist
	 */
	public static function select(Config $serverProperties, ?string $name) : void{
		$name = strtolower(trim($name ?? ""));
		if(in_array($name, ProfileOverlay::NONE, true)){
			$serverProperties->remove(ProfileOverlay::SELECTION_KEY);
			return;
		}
		if(self::get($name) === null){
			throw new \InvalidArgumentException("Unknown performance profile \"$name\"");
		}
		$serverProperties->set(ProfileOverlay::SELECTION_KEY, $name);
	}

	/**
	 * Selects a profile for a server that is already set up, changing only the `performance-profile` line of its
	 * server.properties on disk (see ProfileSelectionFile). Applied at the next start.
	 *
	 * @throws \InvalidArgumentException if the profile does not exist
	 * @throws \RuntimeException         if the file cannot be written
	 */
	public static function selectInFile(string $serverPropertiesFile, ?string $name) : void{
		$name = strtolower(trim($name ?? ""));
		if(in_array($name, ProfileOverlay::NONE, true)){
			ProfileSelectionFile::write($serverPropertiesFile, null);
			return;
		}
		if(self::get($name) === null){
			throw new \InvalidArgumentException("Unknown performance profile \"$name\"");
		}
		ProfileSelectionFile::write($serverPropertiesFile, $name);
	}

	/**
	 * At most 2 CPU cores, or at most 2 GB of memory when that is known.
	 */
	public static function isLowResourceMachine(?int $totalRamMb = null, ?int $cores = null) : bool{
		$cores ??= self::detectCores();
		$totalRamMb ??= self::detectTotalMemoryMb();
		return ($cores > 0 && $cores <= 2) || ($totalRamMb !== null && $totalRamMb <= 2048);
	}

	/**
	 * CPU cores available to this server: the machine's cores, lowered to the container's CPU limit when there is one
	 * (a 1-CPU Docker or Pterodactyl container on a 32-core host has 1, not 32). 0 when unknown.
	 */
	public static function detectCores(string $cgroupRoot = "/sys/fs/cgroup") : int{
		$cores = Utils::getCoreCount();
		$limit = self::detectCpuLimit($cgroupRoot);
		//compared as floats before any int cast: a huge quota ("no limit" on some runtimes) does not fit in an int
		if($limit === null || ($cores > 0 && $limit >= $cores) || $limit >= (float) PHP_INT_MAX){
			return $cores;
		}
		$limited = max(1, (int) ceil($limit));
		return $cores > 0 ? min($cores, $limited) : $limited;
	}

	/**
	 * The container's CPU limit in CPUs (quota / period, e.g. 1.5), from cgroup v2 `cpu.max` or cgroup v1
	 * `cpu.cfs_quota_us` / `cpu.cfs_period_us`. Null when there is no limit or it cannot be read (not Linux, no cgroup
	 * files, "max", -1).
	 */
	public static function detectCpuLimit(string $cgroupRoot = "/sys/fs/cgroup") : ?float{
		$v2 = @file_get_contents($cgroupRoot . "/cpu.max");
		if(is_string($v2)){
			if(preg_match('/^(\d+)\s+(\d+)\s*$/', $v2, $m) === 1){
				return self::cpuQuota((int) $m[1], (int) $m[2]);
			}
			return null; //"max 100000": no limit
		}
		foreach(["cpu", "cpu,cpuacct", "cpuacct,cpu"] as $controller){
			$quota = @file_get_contents($cgroupRoot . "/" . $controller . "/cpu.cfs_quota_us");
			$period = @file_get_contents($cgroupRoot . "/" . $controller . "/cpu.cfs_period_us");
			if(is_string($quota) && is_string($period)){
				$quota = trim($quota);
				$period = trim($period);
				return preg_match('/^\d+$/', $quota) === 1 && preg_match('/^\d+$/', $period) === 1 ? self::cpuQuota((int) $quota, (int) $period) : null;
			}
		}
		return null;
	}

	private static function cpuQuota(int $quota, int $period) : ?float{
		return $quota > 0 && $period > 0 ? $quota / $period : null;
	}

	/**
	 * Memory available to this server in MB: the container limit when there is one (cgroup v2 or v1), otherwise the
	 * machine's RAM. Null where it cannot be read (Windows, macOS).
	 */
	public static function detectTotalMemoryMb() : ?int{
		$machine = null;
		$meminfo = @file_get_contents("/proc/meminfo");
		if(is_string($meminfo) && preg_match('/^MemTotal:\s+(\d+) kB/m', $meminfo, $m) === 1){
			$machine = intdiv((int) $m[1], 1024);
		}
		foreach(["/sys/fs/cgroup/memory.max", "/sys/fs/cgroup/memory/memory.limit_in_bytes"] as $file){
			$limit = @file_get_contents($file);
			if(is_string($limit) && is_numeric(trim($limit))){
				$mb = intdiv((int) trim($limit), 1048576);
				if($mb > 0 && ($machine === null || $mb < $machine)){
					return $machine === null ? $mb : min($machine, $mb);
				}
			}
		}
		return $machine;
	}

	/** Profile currently selected in a server.properties Config, null if none. */
	public static function getSelected(Config $serverProperties) : ?string{
		$value = $serverProperties->get(ProfileOverlay::SELECTION_KEY, "");
		$name = strtolower(trim(is_scalar($value) ? (string) $value : ""));
		return in_array($name, ProfileOverlay::NONE, true) ? null : $name;
	}
}
