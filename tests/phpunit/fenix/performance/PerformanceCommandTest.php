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
use pocketmine\permission\DefaultPermissions;
use pocketmine\permission\Permission;
use pocketmine\permission\PermissionManager;
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Config;
use pocketmine\utils\TextFormat;
use pocketmine\YmlServerProperties;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;
use const GLOB_BRACE;

/**
 * What /perf profile writes, and that the choice survives the server saving its own copy of server.properties later.
 */
class PerformanceCommandTest extends TestCase{
	private string $dir;

	protected function setUp() : void{
		ProfileOverlay::reset();
		PerformanceProfileRegistry::reset();
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-command-test-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
		copy(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"), Path::join($this->dir, "pocketmine.yml"));
		file_put_contents(Path::join($this->dir, "server.properties"), "#Properties Config file\nmotd=Test\nwhite-list=off\nview-distance=16\nperformance-profile=lobby\n");
	}

	protected function tearDown() : void{
		ProfileOverlay::reset();
		PerformanceProfileRegistry::reset();
		$files = glob(Path::join($this->dir, "{,.}*"), GLOB_BRACE);
		foreach($files === false ? [] : $files as $file){
			if(is_file($file)){
				unlink($file);
			}
		}
		rmdir($this->dir);
	}

	private function startServerConfig() : ServerConfigGroup{
		$group = new ServerConfigGroup(
			new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML),
			new Config(Path::join($this->dir, "server.properties"), Config::PROPERTIES)
		);
		$group->getConfigInt("view-distance", 16); // the server reads its configuration at startup
		return $group;
	}

	private function properties() : string{
		return (string) file_get_contents(Path::join($this->dir, "server.properties"));
	}

	public function testSelectionSurvivesALaterSaveOfTheServersOwnCopy() : void{
		$group = $this->startServerConfig();
		self::assertSame("lobby", ProfileOverlay::getActive()?->getProfile()?->getName());

		self::assertSame("lobby", PerformanceCommand::applySelection($this->dir, "none"));
		self::assertStringNotContainsString("performance-profile", $this->properties());

		// an operator then runs /whitelist on: upstream saves its in-memory server.properties over the file
		$group->setConfigBool("white-list", true);
		$group->save();
		self::assertStringNotContainsString("performance-profile", $this->properties(), "the old selection must not come back");
		self::assertStringContainsString("white-list=1", $this->properties());

		PerformanceCommand::applySelection($this->dir, "survival");
		$group->setConfigString("motd", "Changed");
		$group->save();
		self::assertStringContainsString("performance-profile=survival", $this->properties());
	}

	public function testSelectingAloneDoesNotMakeTheServerRewriteTheFile() : void{
		$group = $this->startServerConfig();
		PerformanceCommand::applySelection($this->dir, "minigames");
		// the owner edits the file afterwards, e.g. in a host panel
		file_put_contents(Path::join($this->dir, "server.properties"), $this->properties() . "# my note\n");
		$group->save(); // nothing else changed, so upstream does not write
		self::assertStringContainsString("# my note", $this->properties());
		self::assertStringContainsString("performance-profile=minigames", $this->properties());
	}

	public function testUnknownProfileIsRefused() : void{
		$this->startServerConfig();
		$this->expectException(\InvalidArgumentException::class);
		PerformanceCommand::applySelection($this->dir, "turbo");
	}

	public function testStatusLines() : void{
		$overlay = ProfileOverlay::create(
			new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML),
			new Config(Path::join($this->dir, "server.properties"), Config::PROPERTIES),
			"lobby"
		);
		$text = fn(?string $onDisk) : string => TextFormat::clean(implode("\n", PerformanceCommand::statusLines($overlay, $onDisk, "eng")));

		self::assertStringContainsString("Active performance profile: lobby", $text("lobby"));
		self::assertStringNotContainsString("restart", $text("lobby"));
		self::assertStringContainsString("Selected in server.properties: survival (restart the server to apply it)", $text("survival"));
		self::assertStringContainsString("Selected in server.properties: none", $text(null));
		self::assertStringContainsString("unknown performance profile \"turbo\"", $text("turbo"));
		self::assertStringNotContainsString("Selected in server.properties", $text("turbo"), "an unknown name is not pending");
		self::assertStringContainsString("No performance profile is active", TextFormat::clean(implode("\n", PerformanceCommand::statusLines(null, null, "eng"))));
	}

	public function testPlayersSeeRelativePaths() : void{
		$file = Path::join($this->dir, "timings", "performance_x.txt");
		self::assertSame("timings/performance_x.txt", PerformanceCommand::shownPath($file, $this->dir, true));
		self::assertSame($file, PerformanceCommand::shownPath($file, $this->dir, false));
	}

	public function testCommandNeedsTheOperatorPermission() : void{
		if(PermissionManager::getInstance()->getPermission(PerformanceCommand::PERMISSION) === null){
			DefaultPermissions::registerPermission(new Permission(PerformanceCommand::PERMISSION, "test")); // FenixCommands does this at startup
		}
		self::assertSame([PerformanceCommand::PERMISSION], (new PerformanceCommand())->getPermissions());
	}

	public function testEmptyTimingsHostThroughServerConfigGroup() : void{
		$yml = new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML);
		$yml->setNested("timings.host", null); // what "host:" with nothing after it parses to
		$group = new ServerConfigGroup($yml, new Config(Path::join($this->dir, "server.properties"), Config::PROPERTIES));
		self::assertSame("", $group->getPropertyString(YmlServerProperties::TIMINGS_HOST, TimingsHost::DEFAULT_HOST));
		self::assertTrue(TimingsHost::isDisabled($group->getPropertyString(YmlServerProperties::TIMINGS_HOST, TimingsHost::DEFAULT_HOST)));
	}

	public function testMissingTimingsHostKeepsTheDefault() : void{
		$yml = new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML);
		$yml->removeNested("timings.host");
		$group = new ServerConfigGroup($yml, new Config(Path::join($this->dir, "server.properties"), Config::PROPERTIES));
		self::assertSame(TimingsHost::DEFAULT_HOST, $group->getPropertyString(YmlServerProperties::TIMINGS_HOST, TimingsHost::DEFAULT_HOST));
	}
}
