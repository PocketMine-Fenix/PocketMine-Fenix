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

use pocketmine\fenix\privacy\ExternalReports;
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
use function is_int;
use function is_scalar;
use function is_string;
use function min;
use function strtolower;
use function trim;
use function yaml_parse_file;

/**
 * Applies the selected performance profile on top of pocketmine.yml and server.properties, in memory only.
 *
 * For every setting of the profile, decided once when the server first reads its configuration:
 *  1. A value given on the command line (--key=value) wins.
 *  2. A key listed in `performance-profile-keep` (server.properties, comma separated) is never touched.
 *  3. A value in the owner's file that differs from the value Fenix ships wins ("changed by hand").
 *  4. Otherwise (key missing, or exactly the shipped value) the profile value is used. Note that this means a value
 *     set on purpose to the shipped default (for example view-distance=16) counts as untouched; rule 2 is the way to
 *     keep it.
 *  5. `settings.async-workers` is applied as a cap: min(what `auto` gives on this machine, the profile value).
 * A server.properties value changed later while the server runs (for example by a plugin) is used as is; a plugin
 * that sets exactly the value the file had at startup cannot be told apart from no change, so the profile value stays.
 *
 * Nothing is ever written to the owner's files. Hooked from ServerConfigGroup (see PERFORMANCE.md).
 */
final class ProfileOverlay{
	/** server.properties key (or --performance-profile=<name>) holding the selected profile. */
	public const SELECTION_KEY = "performance-profile";
	/** server.properties key (or --performance-profile-keep=...) listing settings the profile must not touch. */
	public const KEEP_KEY = "performance-profile-keep";

	/** Words that mean "no profile". */
	public const NONE = ["", "none", "off", "default", "false"];

	/** @phpstan-var \WeakMap<Config, self>|null */
	private static ?\WeakMap $instances = null;
	/** @phpstan-var \WeakReference<self>|null */
	private static ?\WeakReference $active = null;
	/** @phpstan-var array<mixed>|null */
	private static ?array $shippedYml = null;

	/** pocketmine.yml keys whose existing-but-empty value means "" rather than "use the default" */
	public const EMPTY_MEANS_EMPTY = ["timings.host"];

	/**
	 * @var ProfileDecision[]
	 * @phpstan-var array<string, ProfileDecision>
	 */
	private array $decisions = [];
	/** @phpstan-var \WeakReference<Config>|null the server's own in-memory server.properties */
	private ?\WeakReference $serverPropertiesConfig = null;
	private bool $selectedOnCommandLine = false;

	/**
	 * @param string[] $keep keys the owner excluded (with or without the "file:" prefix)
	 * @phpstan-param \Closure(string) : mixed $ymlValue      value of a pocketmine.yml key in the owner's file, null if missing
	 * @phpstan-param \Closure(string) : mixed $propertyValue value of a server.properties key in the owner's file, null if missing
	 * @phpstan-param list<string> $keep
	 */
	private function __construct(
		private ?PerformanceProfile $profile,
		private string $requestedName,
		\Closure $ymlValue,
		\Closure $propertyValue,
		private array $keep,
		private string $lang,
		?int $cores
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
				$default = ProfileKeys::serverPropertiesDefault($key);
			}
			$effective = $setting->getValue();
			if(ProfileKeys::isWorkersCap($setting->getFile(), $key) && is_int($effective)){
				$effective = min(ProfileKeys::autoWorkers($cores), $effective);
			}
			if(self::commandLineValue($key) !== null){
				$status = ProfileDecision::COMMAND_LINE;
			}elseif(in_array($key, $keep, true) || in_array($id, $keep, true)){
				$status = ProfileDecision::EXCLUDED;
			}elseif($fileValue === null || ProfileSetting::sameValue($fileValue, $default)){
				$status = ProfileDecision::APPLIED;
			}else{
				$status = ProfileDecision::KEPT;
			}
			$this->decisions[$id] = new ProfileDecision($setting, $status, $fileValue, $default, $effective);
		}
	}

	/**
	 * Builds the overlay for the given configuration files. Never throws: a broken or unknown profile only logs.
	 *
	 * @param string|null $selection profile name to use instead of the one selected in server.properties
	 * @param int|null    $cores     CPU cores to compute the worker cap with (default: this machine)
	 */
	public static function create(Config $pocketmineYml, Config $serverProperties, ?string $selection = null, ?PerformanceProfileRegistry $registry = null, ?\Logger $logger = null, ?int $cores = null) : self{
		return self::build(
			fn(string $key) : mixed => $pocketmineYml->getNested($key),
			fn(string $key) : mixed => $serverProperties->exists($key) ? $serverProperties->get($key) : null,
			$selection,
			$registry,
			$logger,
			$cores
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
		$props = self::readPropertiesFile(Path::join($dataPath, "server.properties"));
		return self::build(
			fn(string $key) : mixed => self::nested($yml, $key),
			fn(string $key) : mixed => $props[$key] ?? null,
			$profileName,
			$registry,
			null,
			null
		);
	}

	/**
	 * @return string[]|int[]|float[]|bool[]
	 * @phpstan-return array<int|string, string|int|float|bool>
	 */
	public static function readPropertiesFile(string $file) : array{
		$content = is_file($file) ? @file_get_contents($file) : "";
		return Config::parseProperties(is_string($content) ? $content : "");
	}

	/**
	 * @phpstan-param \Closure(string) : mixed $ymlValue
	 * @phpstan-param \Closure(string) : mixed $propertyValue
	 */
	private static function build(\Closure $ymlValue, \Closure $propertyValue, ?string $selection, ?PerformanceProfileRegistry $registry, ?\Logger $logger, ?int $cores) : self{
		$language = $propertyValue("language");
		$lang = Messages::langFromCode(is_string($language) ? $language : Messages::FALLBACK_LANG);
		$selected = $propertyValue(self::SELECTION_KEY);
		$fromCommandLine = $selection === null ? self::commandLineValue(self::SELECTION_KEY) : null;
		$requested = strtolower(trim($selection ?? $fromCommandLine ?? (is_scalar($selected) ? (string) $selected : "")));
		$keepValue = self::commandLineValue(self::KEEP_KEY) ?? $propertyValue(self::KEEP_KEY);
		$keep = self::parseKeepList(is_scalar($keepValue) ? (string) $keepValue : "");
		$profile = null;
		if(!in_array($requested, self::NONE, true)){
			$registry ??= PerformanceProfileRegistry::getDefault();
			foreach($registry->getErrors() as $error){
				$logger?->error(Messages::get($lang, "profile.broken", $error));
			}
			$profile = $registry->get($requested);
			if($profile === null){
				$logger?->warning(Messages::get($lang, "profile.unknown", $requested, implode(", ", $registry->getNames())));
			}
		}
		$overlay = new self($profile, $requested, $ymlValue, $propertyValue, $keep, $lang, $cores);
		$overlay->selectedOnCommandLine = $fromCommandLine !== null;
		if($logger !== null){
			$overlay->logSummary($logger);
		}
		return $overlay;
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public static function parseKeepList(string $value) : array{
		$result = [];
		foreach(explode(",", $value, 64) as $item){
			$item = strtolower(trim($item));
			if($item !== ""){
				$result[] = $item;
			}
		}
		return $result;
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
			$overlay->serverPropertiesConfig = \WeakReference::create($serverProperties);
			$instances[$serverProperties] = $overlay;
			self::$active = \WeakReference::create($overlay);
		}
		return $overlay;
	}

	/**
	 * Hook for ServerConfigGroup::getProperty(): the value the server should use for a pocketmine.yml key.
	 * Also the hook of ExternalReports (crash reports and statistics stay off without the operator's opt-in).
	 */
	public static function property(Config $pocketmineYml, Config $serverProperties, string $key, mixed $fileValue) : mixed{
		return ExternalReports::property($pocketmineYml, $key, self::profileProperty($pocketmineYml, $serverProperties, $key, $fileValue));
	}

	private static function profileProperty(Config $pocketmineYml, Config $serverProperties, string $key, mixed $fileValue) : mixed{
		$decision = self::for($pocketmineYml, $serverProperties)->decisions[ProfileSetting::FILE_POCKETMINE_YML . ":" . $key] ?? null;
		if($decision !== null && $decision->isApplied()){
			return $decision->getEffectiveValue();
		}
		// `host:` with nothing after it is null in YAML, which would otherwise mean "use the default"
		if($fileValue === null && in_array($key, self::EMPTY_MEANS_EMPTY, true) && self::hasNested($pocketmineYml->getAll(), $key)){
			return "";
		}
		return $fileValue;
	}

	/**
	 * Hook for ServerConfigGroup::getConfig*(): the value the server should use for a server.properties key.
	 */
	public static function serverProperty(Config $pocketmineYml, Config $serverProperties, string $key, mixed $defaultValue) : mixed{
		$current = $serverProperties->exists($key) ? $serverProperties->get($key) : null;
		$decision = self::for($pocketmineYml, $serverProperties)->decisions[ProfileSetting::FILE_SERVER_PROPERTIES . ":" . $key] ?? null;
		// a value set after startup (e.g. setConfigInt() from a plugin) is used as is
		if($decision !== null && $decision->isApplied() && ProfileSetting::sameValue($current, $decision->getFileValue())){
			return $decision->getEffectiveValue();
		}
		return $current ?? $defaultValue;
	}

	/** The overlay of the running server, once its configuration has been read. */
	public static function getActive() : ?self{
		return self::$active?->get();
	}

	/**
	 * @internal for tests: forget every overlay and the cached shipped defaults
	 */
	public static function reset() : void{
		self::$instances = null;
		self::$active = null;
		self::$shippedYml = null;
	}

	public function getProfile() : ?PerformanceProfile{ return $this->profile; }

	/** Whether the profile was chosen with --performance-profile on the command line. */
	public function isSelectedOnCommandLine() : bool{ return $this->selectedOnCommandLine; }

	/**
	 * Writes a new selection into the server's in-memory server.properties WITHOUT marking it as changed. Upstream
	 * saves that copy over the file at shutdown whenever something else changed it (/whitelist, /difficulty, a plugin
	 * calling setConfig*()); keeping it in sync means such a save writes the new selection instead of the old one,
	 * while a server where nothing else changed still does not rewrite the file.
	 */
	public static function syncSelection(?string $name) : void{
		$config = self::getActive()?->serverPropertiesConfig?->get();
		if($config === null){
			return;
		}
		$changed = $config->hasChanged();
		if($name === null){
			$config->remove(self::SELECTION_KEY);
		}else{
			$config->set(self::SELECTION_KEY, $name);
		}
		$config->setChanged($changed);
	}

	/** Profile name as written by the owner ("" when none was chosen). */
	public function getRequestedName() : string{ return $this->requestedName; }

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function getKeepList() : array{ return $this->keep; }

	/**
	 * @return ProfileDecision[]
	 * @phpstan-return array<string, ProfileDecision>
	 */
	public function getDecisions() : array{ return $this->decisions; }

	private function logSummary(\Logger $logger) : void{
		if($this->profile === null){
			return;
		}
		$applied = [];
		$kept = [];
		foreach($this->decisions as $decision){
			$key = $decision->getSetting()->getKey();
			if($decision->isApplied()){
				$applied[] = $key . "=" . ProfileSetting::display($decision->getEffectiveValue());
			}elseif($decision->getStatus() === ProfileDecision::KEPT || $decision->getStatus() === ProfileDecision::EXCLUDED){
				$kept[] = $key . "=" . ProfileSetting::display($decision->getFileValue());
			}
		}
		$logger->info(Messages::get($this->lang, "profile.active", $this->profile->getName(), (string) count($applied), (string) count($this->decisions), implode(", ", $applied)));
		if(count($kept) > 0){
			$logger->info(Messages::get($this->lang, "profile.kept", implode(", ", $kept)));
		}
	}

	private static function getShippedYmlDefault(string $key) : mixed{
		if(self::$shippedYml === null){
			try{
				$parsed = @yaml_parse_file(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"));
			}catch(\ErrorException){
				$parsed = null;
			}
			self::$shippedYml = is_array($parsed) ? $parsed : [];
		}
		return self::nested(self::$shippedYml, $key);
	}

	/**
	 * @phpstan-param array<mixed> $data
	 */
	private static function hasNested(array $data, string $key) : bool{
		$value = $data;
		foreach(explode(".", $key, 16) as $part){
			if(!is_array($value) || !array_key_exists($part, $value)){
				return false;
			}
			$value = $value[$part];
		}
		return true;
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
