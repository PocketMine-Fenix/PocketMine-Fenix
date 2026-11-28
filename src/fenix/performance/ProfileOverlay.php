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
use pocketmine\utils\Config;
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function array_key_exists;
use function count;
use function explode;
use function file_get_contents;
use function getopt;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_scalar;
use function is_string;
use function strtolower;
use function trim;
use function yaml_parse_file;

/**
 * Applies the selected performance profile on top of pocketmine.yml and server.properties, in memory only.
 *
 * Rules, decided once per setting when the server first reads its configuration:
 *  1. A value given on the command line (--key=value) always wins.
 *  2. A value the owner changed by hand (different from the value Fenix ships) always wins.
 *  3. Otherwise (value missing or still the shipped default) the profile value is used.
 *
 * Nothing is ever written to the owner's files, so a profile survives updates (new releases bring improved profile
 * files), never overwrites hand-made changes, and is reverted by removing `performance-profile` from server.properties.
 *
 * Hooked from ServerConfigGroup (see PERFORMANCE.md, "Hooks into upstream files").
 */
final class ProfileOverlay{
	/** server.properties key (or --performance-profile=<name> command line option) holding the selected profile. */
	public const SELECTION_KEY = "performance-profile";

	/** Words that mean "no profile". */
	public const NONE = ["", "none", "off", "default", "false"];

	/**
	 * Defaults Server uses for the server.properties keys that profiles may change.
	 * @var array<string, mixed>
	 */
	public const SERVER_PROPERTIES_DEFAULTS = [
		"view-distance" => Server::DEFAULT_MAX_VIEW_DISTANCE,
	];

	/** @phpstan-var \WeakMap<Config, self>|null */
	private static ?\WeakMap $instances = null;
	/** @phpstan-var \WeakReference<self>|null */
	private static ?\WeakReference $active = null;
	/** @phpstan-var array<mixed>|null */
	private static ?array $shippedYml = null;

	/**
	 * @var ProfileDecision[]
	 * @phpstan-var array<string, ProfileDecision>
	 */
	private array $decisions = [];

	/**
	 * @phpstan-param \Closure(string) : mixed $ymlValue      value of a pocketmine.yml key in the owner's file, null if missing
	 * @phpstan-param \Closure(string) : mixed $propertyValue value of a server.properties key in the owner's file, null if missing
	 */
	private function __construct(
		private ?PerformanceProfile $profile,
		private string $requestedName,
		\Closure $ymlValue,
		\Closure $propertyValue,
		private string $lang
	){
		if($profile === null){
			return;
		}
		foreach(Utils::stringifyKeys($profile->getSettings()) as $id => $setting){
			$key = $setting->getKey();
			if($setting->getFile() === ProfileSetting::FILE_POCKETMINE_YML){
				$fileValue = $ymlValue($key);
				$default = self::getShippedYmlDefault($key);
			}else{
				$fileValue = $propertyValue($key);
				$default = self::SERVER_PROPERTIES_DEFAULTS[$key] ?? null;
			}
			$untouched = $fileValue === null || ProfileSetting::sameValue($fileValue, $default);
			if(self::commandLineValue($key) !== null){
				$status = ProfileDecision::COMMAND_LINE;
			}else{
				$status = $untouched ? ProfileDecision::APPLIED : ProfileDecision::KEPT;
			}
			$this->decisions[$id] = new ProfileDecision($setting, $status, $fileValue, $default);
		}
	}

	/**
	 * Builds the overlay for the given configuration files. Never throws: a broken or unknown profile only logs.
	 *
	 * @param string|null $selection profile name to use instead of the one selected in server.properties
	 */
	public static function create(Config $pocketmineYml, Config $serverProperties, ?string $selection = null, ?PerformanceProfileRegistry $registry = null, ?\Logger $logger = null) : self{
		return self::build(
			fn(string $key) : mixed => $pocketmineYml->getNested($key),
			fn(string $key) : mixed => $serverProperties->exists($key) ? $serverProperties->get($key) : null,
			$selection,
			$registry,
			$logger
		);
	}

	/**
	 * Previews what a profile would do with the files currently on disk (used by the command and the wizard).
	 * Missing files are treated as empty and are NOT created.
	 */
	public static function preview(string $dataPath, string $profileName, ?PerformanceProfileRegistry $registry = null) : self{
		$ymlFile = Path::join($dataPath, "pocketmine.yml");
		$yml = is_file($ymlFile) ? @yaml_parse_file($ymlFile) : [];
		$yml = is_array($yml) ? $yml : [];
		$propsFile = Path::join($dataPath, "server.properties");
		$propsContent = is_file($propsFile) ? @file_get_contents($propsFile) : "";
		$props = Config::parseProperties(is_string($propsContent) ? $propsContent : "");
		return self::build(
			fn(string $key) : mixed => self::nested($yml, $key),
			fn(string $key) : mixed => $props[$key] ?? null,
			$profileName,
			$registry,
			null
		);
	}

	/**
	 * @phpstan-param \Closure(string) : mixed $ymlValue
	 * @phpstan-param \Closure(string) : mixed $propertyValue
	 */
	private static function build(\Closure $ymlValue, \Closure $propertyValue, ?string $selection, ?PerformanceProfileRegistry $registry, ?\Logger $logger) : self{
		$language = $propertyValue("language");
		$lang = Messages::langFromCode(is_string($language) ? $language : Messages::FALLBACK_LANG);
		$selected = $propertyValue(self::SELECTION_KEY);
		$requested = strtolower(trim($selection ?? self::commandLineValue(self::SELECTION_KEY) ?? (is_scalar($selected) ? (string) $selected : "")));
		$profile = null;
		if(!in_array($requested, self::NONE, true)){
			try{
				$registry ??= PerformanceProfileRegistry::getDefault();
				$profile = $registry->get($requested);
				if($profile === null){
					$logger?->warning(Messages::get($lang, "profile.unknown", $requested, implode(", ", $registry->getNames())));
				}
			}catch(\InvalidArgumentException $e){
				$logger?->error(Messages::get($lang, "profile.broken", $e->getMessage()));
			}
		}
		$overlay = new self($profile, $requested, $ymlValue, $propertyValue, $lang);
		if($logger !== null){
			$overlay->logSummary($logger);
		}
		return $overlay;
	}

	private static function commandLineValue(string $key) : ?string{
		$v = getopt("", ["$key::"]);
		return isset($v[$key]) && is_string($v[$key]) ? $v[$key] : null;
	}

	private static function for(Config $pocketmineYml, Config $serverProperties) : self{
		/** @phpstan-var \WeakMap<Config, self> $instances */
		$instances = self::$instances ??= new \WeakMap();
		$overlay = $instances[$serverProperties] ?? null;
		if($overlay === null){
			$overlay = self::create($pocketmineYml, $serverProperties, null, null, \GlobalLogger::get());
			$instances[$serverProperties] = $overlay;
			self::$active = \WeakReference::create($overlay);
		}
		return $overlay;
	}

	/**
	 * Hook for ServerConfigGroup::getProperty(): the value the server should use for a pocketmine.yml key.
	 */
	public static function property(Config $pocketmineYml, Config $serverProperties, string $key, mixed $fileValue) : mixed{
		$decision = self::for($pocketmineYml, $serverProperties)->decisions[ProfileSetting::FILE_POCKETMINE_YML . ":" . $key] ?? null;
		return $decision !== null && $decision->isApplied() ? $decision->getSetting()->getValue() : $fileValue;
	}

	/**
	 * Hook for ServerConfigGroup::getConfig*(): the value the server should use for a server.properties key.
	 */
	public static function serverProperty(Config $pocketmineYml, Config $serverProperties, string $key, mixed $defaultValue) : mixed{
		$decision = self::for($pocketmineYml, $serverProperties)->decisions[ProfileSetting::FILE_SERVER_PROPERTIES . ":" . $key] ?? null;
		if($decision !== null && $decision->isApplied()){
			return $decision->getSetting()->getValue();
		}
		return $serverProperties->exists($key) ? $serverProperties->get($key) : $defaultValue;
	}

	/** The overlay of the running server, once its configuration has been read. */
	public static function getActive() : ?self{
		return self::$active?->get();
	}

	public function getProfile() : ?PerformanceProfile{ return $this->profile; }

	/** Profile name as written by the owner ("" when none was chosen). */
	public function getRequestedName() : string{ return $this->requestedName; }

	/**
	 * @return ProfileDecision[]
	 * @phpstan-return array<string, ProfileDecision>
	 */
	public function getDecisions() : array{ return $this->decisions; }

	private function logSummary(\Logger $logger) : void{
		if($this->profile === null){
			return;
		}
		$applied = 0;
		$kept = [];
		foreach($this->decisions as $decision){
			if($decision->isApplied()){
				$applied++;
			}elseif($decision->getStatus() === ProfileDecision::KEPT){
				$kept[] = $decision->getSetting()->getKey() . "=" . ProfileSetting::display($decision->getFileValue());
			}
		}
		$logger->info(Messages::get($this->lang, "profile.active", $this->profile->getName(), (string) $applied, (string) count($this->decisions)));
		if(count($kept) > 0){
			$logger->info(Messages::get($this->lang, "profile.kept", implode(", ", $kept)));
		}
	}

	private static function getShippedYmlDefault(string $key) : mixed{
		if(self::$shippedYml === null){
			$parsed = @yaml_parse_file(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"));
			self::$shippedYml = is_array($parsed) ? $parsed : [];
		}
		return self::nested(self::$shippedYml, $key);
	}

	/**
	 * @phpstan-param array<mixed> $data
	 */
	private static function nested(array $data, string $key) : mixed{
		$value = $data;
		foreach(explode(".", $key, 16) as $part){
			if(!is_array($value) || !array_key_exists($part, $value)){
				return null;
			}
			$value = $value[$part];
		}
		return $value;
	}
}
