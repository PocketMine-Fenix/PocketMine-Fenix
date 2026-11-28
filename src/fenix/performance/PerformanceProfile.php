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

use pocketmine\utils\Utils;
use function array_key_exists;
use function is_array;
use function is_string;
use function preg_match;
use function trim;

/**
 * A named set of overrides for existing pocketmine.yml / server.properties settings, loaded from
 * resources/fenix/performance-profiles/<name>.yml.
 */
final class PerformanceProfile{
	/**
	 * @var ProfileSetting[]
	 * @phpstan-var array<string, ProfileSetting>
	 */
	private array $settings = [];

	/**
	 * @param string[]         $descriptions language code => one-line description
	 * @param ProfileSetting[] $settings
	 * @phpstan-param array<string, string> $descriptions
	 * @phpstan-param list<ProfileSetting> $settings
	 */
	public function __construct(
		private string $name,
		private array $descriptions,
		array $settings
	){
		if(preg_match('/^[a-z0-9][a-z0-9-]*$/', $name) !== 1){
			throw new \InvalidArgumentException("Invalid profile name \"$name\"");
		}
		foreach($settings as $setting){
			if(isset($this->settings[$setting->getId()])){
				throw new \InvalidArgumentException("Profile $name sets " . $setting->getId() . " twice");
			}
			$this->settings[$setting->getId()] = $setting;
		}
	}

	public function getName() : string{ return $this->name; }

	public function getDescription(string $lang) : string{
		return $this->descriptions[$lang] ?? $this->descriptions[Messages::FALLBACK_LANG] ?? "";
	}

	/**
	 * @return ProfileSetting[]
	 * @phpstan-return array<string, ProfileSetting>
	 */
	public function getSettings() : array{ return $this->settings; }

	public function getSetting(string $file, string $key) : ?ProfileSetting{
		return $this->settings[$file . ":" . $key] ?? null;
	}

	/**
	 * Builds a profile from the parsed contents of a profile YAML file.
	 *
	 * @param mixed[] $data
	 * @phpstan-param array<mixed> $data
	 */
	public static function fromArray(string $name, array $data) : self{
		$descriptions = self::stringMap($data["description"] ?? null, "$name: description");
		$settings = [];
		foreach([ProfileSetting::FILE_POCKETMINE_YML, ProfileSetting::FILE_SERVER_PROPERTIES] as $file){
			$section = $data[$file] ?? [];
			if(!is_array($section)){
				throw new \InvalidArgumentException("$name: \"$file\" must be a map of settings");
			}
			foreach(Utils::promoteKeys($section) as $key => $entry){
				if(!is_array($entry) || !array_key_exists("value", $entry)){
					throw new \InvalidArgumentException("$name: $file:$key must have a \"value\"");
				}
				$value = $entry["value"];
				unset($entry["value"]);
				ProfileKeys::validate($file, (string) $key, $value);
				$settings[] = new ProfileSetting($file, (string) $key, $value, self::stringMap($entry, "$name: $file:$key"));
			}
		}
		return new self($name, $descriptions, $settings);
	}

	/**
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private static function stringMap(mixed $value, string $what) : array{
		if(!is_array($value) || !isset($value[Messages::FALLBACK_LANG]) || !isset($value["spa"])){
			throw new \InvalidArgumentException("$what needs an English (eng) and a Spanish (spa) text");
		}
		$result = [];
		foreach(Utils::promoteKeys($value) as $lang => $text){
			if(!is_string($text) || trim($text) === ""){
				throw new \InvalidArgumentException("$what: text for \"$lang\" must be a non-empty string");
			}
			$result[(string) $lang] = trim($text);
		}
		return $result;
	}
}
