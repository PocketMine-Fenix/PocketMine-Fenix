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

namespace pocketmine\fenix\privacy;

use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\utils\Config;
use pocketmine\utils\Utils;
use pocketmine\YmlServerProperties;
use function array_key_exists;
use function count;
use function getopt;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function strtolower;
use function trim;

/**
 * Keeps upstream's crash auto-report and anonymous statistics off unless the operator opted in with
 * `fenix.allow-external-reports`, a setting upstream never ships.
 *
 * Upstream turned `anonymous-statistics.enabled` on by default in PocketMine-MP 5.52, so a pocketmine.yml carried over
 * from such an install says `true` without the operator ever choosing it. Without the opt-in, both switches read as
 * false (in memory only: the operator's file is never changed) and the server logs one line saying what was ignored.
 *
 * Hooked from ServerConfigGroup::getProperty(): values from pocketmine.yml through ProfileOverlay::property(), values
 * from the command line (`--auto-report.enabled=1`) through commandLineProperty(). The opt-in is required for both:
 * the command line only decides the switch when the opt-in is given (in pocketmine.yml or as
 * `--fenix.allow-external-reports=true`). Command-line values of the two switches are read strictly, like the opt-in,
 * so `--anonymous-statistics.enabled=false` means off (upstream's `(bool) "false"` would mean on).
 */
final class ExternalReports{
	public const OPT_IN_KEY = YmlServerProperties::FENIX_ALLOW_EXTERNAL_REPORTS;

	/**
	 * Switches that send data to a host PocketMine-Fenix does not run: switch => [host setting, host upstream's code
	 * falls back to, translation key of the feature].
	 */
	private const GUARDED = [
		YmlServerProperties::ANONYMOUS_STATISTICS_ENABLED => [YmlServerProperties::ANONYMOUS_STATISTICS_HOST, "stats.pocketmine.net", "pocketmine.fenix.externalReports.statistics"],
		YmlServerProperties::AUTO_REPORT_ENABLED => [YmlServerProperties::AUTO_REPORT_HOST, "crash.axolotl-pm.org", "pocketmine.fenix.externalReports.crashReports"],
	];

	/** Sections that contain a guarded switch, for code that reads the whole section at once. */
	private const SECTIONS = [
		YmlServerProperties::ANONYMOUS_STATISTICS,
		YmlServerProperties::AUTO_REPORT,
	];

	/** @phpstan-var \WeakMap<Config, self>|null */
	private static ?\WeakMap $instances = null;
	/** @phpstan-var \WeakReference<self>|null */
	private static ?\WeakReference $active = null;

	/**
	 * @param string[] $ignored         switch => host it would have sent to
	 * @param string[] $fromCommandLine ignored switches that were turned on on the command line
	 * @phpstan-param array<string, string> $ignored
	 * @phpstan-param list<string>          $fromCommandLine
	 */
	private function __construct(
		private bool $optedIn,
		private array $ignored,
		private array $fromCommandLine = []
	){}

	/**
	 * @phpstan-param \Closure(string) : mixed       $ymlValue    value of a pocketmine.yml key in the operator's file, null if missing
	 * @phpstan-param (\Closure(string) : mixed)|null $commandLine value given on the command line (as getopt() returns it), null if none
	 */
	public static function evaluate(\Closure $ymlValue, ?\Closure $commandLine = null) : self{
		$commandLine ??= self::commandLineValue(...);
		$optedIn = self::isYes($commandLine(self::OPT_IN_KEY) ?? $ymlValue(self::OPT_IN_KEY));
		$ignored = [];
		$fromCommandLine = [];
		if(!$optedIn){
			foreach(self::GUARDED as $key => [$hostKey, $fallbackHost]){
				$given = $commandLine($key);
				// a command-line value wins, read strictly (see commandLineProperty()); a pocketmine.yml value is read with
				// (bool), which is how upstream's getPropertyBool() reads it, so this is exactly what it would have done
				if($given !== null ? self::isYes($given) : (bool) $ymlValue($key)){
					$host = $commandLine($hostKey) ?? $ymlValue($hostKey);
					$ignored[$key] = is_string($host) && trim($host) !== "" ? $host : $fallbackHost;
					if($given !== null){
						$fromCommandLine[] = $key;
					}
				}
			}
		}
		return new self($optedIn, $ignored, $fromCommandLine);
	}

	/**
	 * Whether a value means "yes". Strict on purpose: only an unmistakable "yes" counts (true, 1, or the strings "1",
	 * "true", "on", "yes" in any case). Used for the opt-in and for command-line values of the guarded switches.
	 */
	public static function isYes(mixed $value) : bool{
		if(is_bool($value)){
			return $value;
		}
		if(is_int($value)){
			return $value === 1;
		}
		return is_string($value) && in_array(strtolower(trim($value)), ["1", "true", "on", "yes"], true);
	}

	/**
	 * The value of a command-line option as getopt() returns it (a string, false for an option without a value, an
	 * array when repeated), or null when it was not given.
	 */
	private static function commandLineValue(string $key) : mixed{
		$v = getopt("", ["$key::"]);
		return $v[$key] ?? null;
	}

	public static function for(Config $pocketmineYml) : self{
		/** @phpstan-var \WeakMap<Config, self> $instances */
		$instances = self::$instances ??= new \WeakMap();
		$guard = $instances[$pocketmineYml] ?? null;
		if($guard === null){
			$guard = self::evaluate(fn(string $key) : mixed => $pocketmineYml->getNested($key));
			$instances[$pocketmineYml] = $guard;
			self::$active = \WeakReference::create($guard);
		}
		return $guard;
	}

	/**
	 * Hook for ServerConfigGroup::getProperty() (through ProfileOverlay::property()): the value the server should use
	 * for a pocketmine.yml key. Never writes anything back to the Config.
	 */
	public static function property(Config $pocketmineYml, string $key, mixed $value) : mixed{
		$isSwitch = array_key_exists($key, self::GUARDED);
		$isSection = in_array($key, self::SECTIONS, true);
		if(!$isSwitch && !$isSection){
			return $value;
		}
		if(self::for($pocketmineYml)->optedIn){
			return $value;
		}
		if($isSwitch){
			return false;
		}
		if(is_array($value)){
			$value["enabled"] = false;
		}
		return $value;
	}

	/**
	 * Hook for ServerConfigGroup::getProperty() when the value came from the command line (`--key=value`, as getopt()
	 * returns it). Without the opt-in a guarded switch reads as false; with it, it reads strictly (isYes()), so
	 * `--anonymous-statistics.enabled=false` is off. Every other key is returned as given.
	 */
	public static function commandLineProperty(Config $pocketmineYml, string $key, mixed $value) : mixed{
		if(array_key_exists($key, self::GUARDED)){
			return self::for($pocketmineYml)->optedIn && self::isYes($value);
		}
		if(in_array($key, self::SECTIONS, true)){
			return self::property($pocketmineYml, $key, $value);
		}
		return $value;
	}

	/** The guard of the running server, once a guarded setting or the opt-in has been read. */
	public static function getActive() : ?self{
		return self::$active?->get();
	}

	/**
	 * @internal for tests: forget every guard
	 */
	public static function reset() : void{
		self::$instances = null;
		self::$active = null;
	}

	public function isOptedIn() : bool{
		return $this->optedIn;
	}

	/**
	 * Switches the operator turned on (in pocketmine.yml or on the command line) that are being ignored, with the host
	 * each would have sent to.
	 *
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	public function getIgnored() : array{
		return $this->ignored;
	}

	/**
	 * The one line to log at startup, or null when nothing was ignored.
	 */
	public function getNotice(FenixLanguage $lang) : ?string{
		if(count($this->ignored) === 0){
			return null;
		}
		$services = [];
		foreach(Utils::stringifyKeys($this->ignored) as $key => $host){
			$source = in_array($key, $this->fromCommandLine, true) ?
				$lang->get("pocketmine.fenix.externalReports.fromCommandLine", ["key" => $key]) :
				$lang->get("pocketmine.fenix.externalReports.fromFile", ["key" => $key]);
			$services[] = $lang->get(self::GUARDED[$key][2], ["host" => $host, "source" => $source]);
		}
		return $lang->get("pocketmine.fenix.externalReports.ignored", [
			"services" => implode(", ", $services),
			"setting" => self::OPT_IN_KEY,
		]);
	}
}
