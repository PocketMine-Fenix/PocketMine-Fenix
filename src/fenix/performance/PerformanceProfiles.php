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
use function in_array;
use function is_scalar;
use function strtolower;
use function trim;

/**
 * Public entry point for choosing a performance profile, meant for the first-run wizard, the /performance command and
 * plugins. Selecting a profile only writes `performance-profile=<name>` to server.properties; the values themselves
 * are applied in memory at startup by ProfileOverlay.
 *
 * Wizard example (the wizard already holds the server.properties Config):
 *
 *   $suggested = PerformanceProfiles::recommend($gameMode, $maxPlayers);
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
	 * Suggests a profile for a new server.
	 *
	 * @param int|null $totalRamMb RAM of the machine (or container) in MB, if known
	 * @param int|null $cores      CPU cores available, if known
	 */
	public static function recommend(GameMode $gameMode, int $maxPlayers, ?int $totalRamMb = null, ?int $cores = null) : string{
		if(($totalRamMb !== null && $totalRamMb <= 2048) || ($cores !== null && $cores <= 2)){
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

	/** Profile currently selected in a server.properties Config, null if none. */
	public static function getSelected(Config $serverProperties) : ?string{
		$value = $serverProperties->get(ProfileOverlay::SELECTION_KEY, "");
		$name = strtolower(trim(is_scalar($value) ? (string) $value : ""));
		return in_array($name, ProfileOverlay::NONE, true) ? null : $name;
	}
}
