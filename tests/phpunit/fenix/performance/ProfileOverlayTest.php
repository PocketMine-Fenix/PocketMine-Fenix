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

use PHPUnit\Framework\TestCase;
use pocketmine\player\GameMode;
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Config;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function copy;
use function glob;
use function is_dir;
use function min;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

class ProfileOverlayTest extends TestCase{
	private string $dir;

	protected function setUp() : void{
		ProfileOverlay::reset();
		PerformanceProfileRegistry::reset();
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-profile-test-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
		copy(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"), Path::join($this->dir, "pocketmine.yml"));
	}

	protected function tearDown() : void{
		ProfileOverlay::reset();
		PerformanceProfileRegistry::reset();
		self::removeDir($this->dir);
	}

	private static function removeDir(string $dir) : void{
		$files = glob(Path::join($dir, "*"));
		foreach($files === false ? [] : $files as $file){
			is_dir($file) ? self::removeDir($file) : unlink($file);
		}
		rmdir($dir);
	}

	private function registry() : PerformanceProfileRegistry{
		return new PerformanceProfileRegistry([PerformanceProfile::fromArray("test", [
			"description" => ["eng" => "Test", "spa" => "Prueba"],
			"pocketmine.yml" => [
				"chunk-ticking.tick-radius" => ["value" => 1, "eng" => "less ticking", "spa" => "menos tick"],
				"chunk-sending.per-tick" => ["value" => 2, "eng" => "fewer chunks", "spa" => "menos chunks"],
				"settings.async-workers" => ["value" => 4, "eng" => "fewer workers", "spa" => "menos workers"],
			],
			"server.properties" => [
				"view-distance" => ["value" => 6, "eng" => "smaller view", "spa" => "menos distancia"],
			],
		])]);
	}

	/** @param array<string, mixed> $properties */
	private function props(array $properties) : Config{
		return new Config(Path::join($this->dir, "server-" . bin2hex(random_bytes(4)) . ".properties"), Config::PROPERTIES, $properties);
	}

	private function yml() : Config{
		return new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML);
	}

	public function testNoProfileChangesNothing() : void{
		$overlay = ProfileOverlay::create($this->yml(), $this->props(["view-distance" => 16]), null, $this->registry());
		self::assertNull($overlay->getProfile());
		self::assertSame([], $overlay->getDecisions());
	}

	public function testDefaultsFollowTheProfile() : void{
		$overlay = ProfileOverlay::create($this->yml(), $this->props(["view-distance" => 16]), "test", $this->registry(), null, 32);
		self::assertSame("test", $overlay->getProfile()?->getName());
		foreach($overlay->getDecisions() as $decision){
			self::assertSame(ProfileDecision::APPLIED, $decision->getStatus(), $decision->getSetting()->getId());
		}
	}

	public function testHandChangedValuesAreKept() : void{
		$yml = $this->yml();
		$yml->setNested("chunk-ticking.tick-radius", 5);
		$overlay = ProfileOverlay::create($yml, $this->props(["view-distance" => 12]), "test", $this->registry());
		$decisions = $overlay->getDecisions();
		self::assertSame(ProfileDecision::KEPT, $decisions["pocketmine.yml:chunk-ticking.tick-radius"]->getStatus());
		self::assertSame(ProfileDecision::KEPT, $decisions["server.properties:view-distance"]->getStatus());
		self::assertSame(ProfileDecision::APPLIED, $decisions["pocketmine.yml:chunk-sending.per-tick"]->getStatus());
	}

	public function testShippedDefaultCountsAsUntouchedUnlessListedInKeep() : void{
		// view-distance=16 on purpose is the shipped default, so the profile changes it ...
		$overlay = ProfileOverlay::create($this->yml(), $this->props(["view-distance" => 16]), "test", $this->registry());
		self::assertTrue($overlay->getDecisions()["server.properties:view-distance"]->isApplied());
		// ... unless the owner lists it in performance-profile-keep
		$overlay = ProfileOverlay::create($this->yml(), $this->props(["view-distance" => 16, ProfileOverlay::KEEP_KEY => "view-distance, pocketmine.yml:chunk-sending.per-tick"]), "test", $this->registry());
		self::assertSame(ProfileDecision::EXCLUDED, $overlay->getDecisions()["server.properties:view-distance"]->getStatus());
		self::assertSame(ProfileDecision::EXCLUDED, $overlay->getDecisions()["pocketmine.yml:chunk-sending.per-tick"]->getStatus());
		self::assertTrue($overlay->getDecisions()["pocketmine.yml:chunk-ticking.tick-radius"]->isApplied());
	}

	public function testWorkersAreACapNeverARaise() : void{
		$small = ProfileOverlay::create($this->yml(), $this->props([]), "test", $this->registry(), null, 4);
		// 4 cores: auto gives 2, so a cap of 4 keeps 2
		self::assertSame(2, $small->getDecisions()["pocketmine.yml:settings.async-workers"]->getEffectiveValue());
		$big = ProfileOverlay::create($this->yml(), $this->props([]), "test", $this->registry(), null, 32);
		self::assertSame(4, $big->getDecisions()["pocketmine.yml:settings.async-workers"]->getEffectiveValue());
		self::assertSame(2, ProfileKeys::autoWorkers(1));
		self::assertSame(2, ProfileKeys::autoWorkers(4));
		self::assertSame(30, ProfileKeys::autoWorkers(32));
	}

	public function testSelectionIsReadFromServerProperties() : void{
		$overlay = ProfileOverlay::create($this->yml(), $this->props([ProfileOverlay::SELECTION_KEY => "Test"]), null, $this->registry());
		self::assertSame("test", $overlay->getProfile()?->getName());

		$overlay = ProfileOverlay::create($this->yml(), $this->props([ProfileOverlay::SELECTION_KEY => "none"]), null, $this->registry());
		self::assertNull($overlay->getProfile());
	}

	public function testUnknownProfileIsIgnored() : void{
		$overlay = ProfileOverlay::create($this->yml(), $this->props([ProfileOverlay::SELECTION_KEY => "nope"]), null, $this->registry());
		self::assertNull($overlay->getProfile());
		self::assertSame("nope", $overlay->getRequestedName());
	}

	public function testRealHookThroughServerConfigGroup() : void{
		$props = $this->props([ProfileOverlay::SELECTION_KEY => "lobby", "view-distance" => 16, "motd" => "hi"]);
		$group = new ServerConfigGroup($this->yml(), $props);

		self::assertSame(6, $group->getConfigInt("view-distance", 16));
		self::assertSame("hi", $group->getConfigString("motd", "x"));
		self::assertSame(0, $group->getPropertyInt("chunk-ticking.tick-radius", 3));
		self::assertSame((string) min(ProfileKeys::autoWorkers(), 4), $group->getPropertyString("settings.async-workers", "auto"));
		self::assertSame(20, $group->getPropertyInt("memory.check-rate", 1), "settings outside the profile are untouched");
		self::assertSame("lobby", ProfileOverlay::getActive()?->getProfile()?->getName());

		// a value set while the server runs (for example by a plugin) is used as is, not the profile's
		$group->setConfigInt("view-distance", 9);
		self::assertSame(9, $group->getConfigInt("view-distance", 16));
	}

	public function testPreviewDoesNotCreateFiles() : void{
		$empty = Path::join($this->dir, "empty");
		mkdir($empty);
		$overlay = ProfileOverlay::preview($empty, "test", $this->registry());
		self::assertCount(4, $overlay->getDecisions());
		self::assertSame([], glob(Path::join($empty, "*")));
	}

	public function testSelectAndRevertInConfig() : void{
		$props = $this->props(["view-distance" => 10]);
		PerformanceProfiles::select($props, "lobby");
		self::assertSame("lobby", PerformanceProfiles::getSelected($props));
		PerformanceProfiles::select($props, "none");
		self::assertNull(PerformanceProfiles::getSelected($props));
		self::assertFalse($props->exists(ProfileOverlay::SELECTION_KEY));

		$this->expectException(\InvalidArgumentException::class);
		PerformanceProfiles::select($props, "does-not-exist");
	}

	public function testRecommend() : void{
		self::assertSame("survival", PerformanceProfiles::recommend(GameMode::SURVIVAL, 20, 8192, 8));
		self::assertSame("lobby", PerformanceProfiles::recommend(GameMode::ADVENTURE, 100, 8192, 8));
		self::assertSame("minigames", PerformanceProfiles::recommend(GameMode::ADVENTURE, 16, 8192, 8));
		self::assertSame("low-resources", PerformanceProfiles::recommend(GameMode::SURVIVAL, 20, 1024, 4));
		self::assertSame("low-resources", PerformanceProfiles::recommend(GameMode::ADVENTURE, 100, 8192, 2));
		self::assertTrue(PerformanceProfiles::isLowResourceMachine(2048, 8));
		self::assertFalse(PerformanceProfiles::isLowResourceMachine(4096, 4));
	}

	public function testSameValue() : void{
		self::assertTrue(ProfileSetting::sameValue("on", true));
		self::assertTrue(ProfileSetting::sameValue(16, "16"));
		self::assertTrue(ProfileSetting::sameValue(["a", "b"], ["b", "a"]));
		self::assertTrue(ProfileSetting::sameValue(null, ""));
		self::assertFalse(ProfileSetting::sameValue(4, 5));
		self::assertFalse(ProfileSetting::sameValue("auto", 4));
	}

	public function testParseKeepList() : void{
		self::assertSame(["view-distance", "settings.async-workers"], ProfileOverlay::parseKeepList(" View-Distance ,, settings.async-workers "));
		self::assertSame([], ProfileOverlay::parseKeepList(""));
	}
}
