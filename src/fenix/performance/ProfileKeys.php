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

use pocketmine\Server;
use pocketmine\utils\Utils;
use function is_int;
use function is_numeric;

/**
 * The only settings a performance profile may change, with the values it may use.
 *
 * This is a code-level allow-list on purpose: a profile file can never touch persistence (saving player data,
 * auto-save itself), authentication (xbox-auth, whitelist), network security (encryption, ports, accepted protocols)
 * or memory limits, whatever the YAML says.
 */
final class ProfileKeys{
	/**
	 * A plain integer in [min, max].
	 */
	public const TYPE_INT = "int";
	/**
	 * A number of async workers: at least 1, and applied as a cap on what `auto` would give on this machine
	 * (min(auto, value)), so a profile never gives a small machine more workers than the default does.
	 */
	public const TYPE_WORKERS_CAP = "workers-cap";

	/**
	 * "file:key" => type, min, max and, for server.properties, the default Server uses (pocketmine.yml defaults are
	 * read from the shipped resources/pocketmine.yml).
	 *
	 * @var array<string, array{type: string, min: int, max: int, default?: int}>
	 */
	public const ALLOWED = [
		ProfileSetting::FILE_SERVER_PROPERTIES . ":view-distance" => ["type" => self::TYPE_INT, "min" => 2, "max" => 32, "default" => Server::DEFAULT_MAX_VIEW_DISTANCE],
		ProfileSetting::FILE_POCKETMINE_YML . ":chunk-ticking.tick-radius" => ["type" => self::TYPE_INT, "min" => 0, "max" => 16],
		ProfileSetting::FILE_POCKETMINE_YML . ":chunk-ticking.blocks-per-subchunk-per-tick" => ["type" => self::TYPE_INT, "min" => 0, "max" => 64],
		ProfileSetting::FILE_POCKETMINE_YML . ":chunk-sending.per-tick" => ["type" => self::TYPE_INT, "min" => 1, "max" => 64],
		ProfileSetting::FILE_POCKETMINE_YML . ":chunk-generation.population-queue-size" => ["type" => self::TYPE_INT, "min" => 1, "max" => 256],
		ProfileSetting::FILE_POCKETMINE_YML . ":settings.async-workers" => ["type" => self::TYPE_WORKERS_CAP, "min" => 1, "max" => 64],
		ProfileSetting::FILE_POCKETMINE_YML . ":network.compression-level" => ["type" => self::TYPE_INT, "min" => 1, "max" => 9],
	];

	private function __construct(){
		//NOOP
	}

	/**
	 * @throws \InvalidArgumentException if a profile may not set this key or this value
	 */
	public static function validate(string $file, string $key, mixed $value) : void{
		$rule = self::ALLOWED[$file . ":" . $key] ?? null;
		if($rule === null){
			throw new \InvalidArgumentException("$file:$key may not be changed by a performance profile");
		}
		if(!is_int($value)){
			throw new \InvalidArgumentException("$file:$key must be a whole number");
		}
		if($value < $rule["min"] || $value > $rule["max"]){
			throw new \InvalidArgumentException("$file:$key must be between {$rule["min"]} and {$rule["max"]}, got $value");
		}
	}

	public static function isWorkersCap(string $file, string $key) : bool{
		return (self::ALLOWED[$file . ":" . $key]["type"] ?? null) === self::TYPE_WORKERS_CAP;
	}

	/** Default Server uses for a server.properties key a profile may change. */
	public static function serverPropertiesDefault(string $key) : ?int{
		return self::ALLOWED[ProfileSetting::FILE_SERVER_PROPERTIES . ":" . $key]["default"] ?? null;
	}

	/**
	 * What `settings.async-workers: auto` gives on this machine: the same formula as Server ("cores - 2", at least 1,
	 * 2 when that is zero or less).
	 */
	public static function autoWorkers(?int $cores = null) : int{
		$processors = ($cores ?? Utils::getCoreCount()) - 2;
		return $processors > 0 ? $processors : 2;
	}

	/**
	 * Number of workers the server will use when the owner's file says $fileValue ("auto" or a number).
	 */
	public static function workersFor(mixed $fileValue, ?int $cores = null) : int{
		if(is_numeric($fileValue)){
			return (int) $fileValue >= 1 ? (int) $fileValue : 1;
		}
		return self::autoWorkers($cores);
	}
}
