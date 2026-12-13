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

namespace pocketmine\fenix\world;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use pocketmine\world\format\io\region\Anvil;
use pocketmine\world\format\io\WorldProviderManager;
use Symfony\Component\Filesystem\Path;
use function array_reverse;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_put_contents;
use function is_dir;
use function is_link;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_replace;
use function symlink;
use function sys_get_temp_dir;
use function unlink;
use const PHP_OS_FAMILY;

/**
 * Upstream's FormatConverter deletes "<world>_converted" before converting and copies and deletes the world folder if
 * moving it fails, following directory links; every world that needs converting is checked first, so that a link in
 * a world download cannot make the conversion delete or read files elsewhere.
 */
final class WorldConversionGuardTest extends TestCase{
	private string $dir;
	private string $worlds;
	private string $world;
	private string $victim;
	/** @var string[] */
	private array $links = [];

	protected function setUp() : void{
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-conversion-guard-" . bin2hex(random_bytes(4)));
		$this->worlds = Path::join($this->dir, "worlds");
		$this->world = Path::join($this->worlds, "w");
		$this->victim = Path::join($this->dir, "victim");
		mkdir(Path::join($this->victim, "sub"), 0777, true);
		file_put_contents(Path::join($this->victim, "important.txt"), "operator data");
		file_put_contents(Path::join($this->victim, "sub", "also.txt"), "operator data");
		JavaWorldBuilder::writeWorld($this->world, [JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(0, [["minecraft:stone", []]])])]);
	}

	protected function tearDown() : void{
		//links first, so that cleaning up never follows them
		foreach(array_reverse($this->links) as $link){
			if(!@unlink($link)){
				@rmdir($link);
			}
		}
		if(is_dir($this->dir)){
			Filesystem::recursiveUnlink($this->dir);
		}
	}

	/**
	 * @return \Generator<string, array{string}>
	 */
	public static function linkKindProvider() : \Generator{
		yield "Windows junction" => ["junction"];
		yield "symbolic link" => ["symlink"];
	}

	private function link(string $kind, string $target, string $link) : void{
		if($kind === "junction"){
			if(PHP_OS_FAMILY !== "Windows"){
				self::markTestSkipped("directory junctions are a Windows feature");
			}
			exec("mklink /J " . escapeshellarg(str_replace("/", "\\", $link)) . " " . escapeshellarg(str_replace("/", "\\", $target)) . " 2>NUL", $output, $code);
			if($code !== 0 || !file_exists($link)){
				self::markTestSkipped("could not create a directory junction");
			}
		}elseif(!@symlink($target, $link)){
			self::markTestSkipped("this system does not allow creating symbolic links");
		}
		$this->links[] = $link;
	}

	private function assertVictimUntouched() : void{
		self::assertFileExists(Path::join($this->victim, "important.txt"));
		self::assertFileExists(Path::join($this->victim, "sub", "also.txt"));
	}

	private static function provider(bool $experimentalImport, string $format = "anvil") : \pocketmine\world\format\io\WorldProviderManagerEntry{
		$manager = new WorldProviderManager();
		JavaWorldFormats::register($manager, $experimentalImport);
		return $manager->getProviderByName($format) ?? throw new \AssertionError("no $format provider");
	}

	/**
	 * Loads the world the way WorldManager does (with its trailing separator) and returns the refusal.
	 */
	private function refusal(bool $experimentalImport, string $format = "anvil", ?string $path = null) : string{
		try{
			self::provider($experimentalImport, $format)->fromPath(($path ?? $this->world) . "/", \GlobalLogger::get());
		}catch(UnsupportedWorldFormatException $e){
			return $e->getMessage();
		}
		self::fail("the world must be refused");
	}

	#[DataProvider("linkKindProvider")]
	public function testAConvertedFolderThatLeadsElsewhereIsRefusedWithTheImportOnOrOff(string $kind) : void{
		$this->link($kind, $this->victim, $this->world . "_converted");
		foreach([true, false] as $experimentalImport){
			$message = $this->refusal($experimentalImport);
			self::assertStringContainsString("\"w_converted\"", $message);
			self::assertStringContainsString("Delete \"w_converted\"", $message, "the operator is told what to do");
		}
		$this->assertVictimUntouched();
	}

	#[DataProvider("linkKindProvider")]
	public function testAConvertedFolderThatLeadsToAnotherWorldIsRefused(string $kind) : void{
		$other = Path::join($this->worlds, "other");
		JavaWorldBuilder::writeWorld($other, []);
		$this->link($kind, $other, $this->world . "_converted");
		self::assertStringContainsString("w_converted", $this->refusal(true));
		self::assertFileExists(Path::join($other, "level.dat"));
	}

	#[DataProvider("linkKindProvider")]
	public function testALinkInsideALeftoverConvertedFolderIsRefused(string $kind) : void{
		mkdir($this->world . "_converted");
		$this->link($kind, $this->victim, Path::join($this->world . "_converted", "db"));
		self::assertStringContainsString("w_converted", $this->refusal(true));
		$this->assertVictimUntouched();
	}

	#[DataProvider("linkKindProvider")]
	public function testAWorldFolderThatIsALinkIsRefused(string $kind) : void{
		$real = Path::join($this->dir, "real-world");
		JavaWorldBuilder::writeWorld($real, []);
		$linked = Path::join($this->worlds, "linked");
		$this->link($kind, $real, $linked);
		self::assertStringContainsString("The world folder \"linked\"", $this->refusal(true, path: $linked));
		self::assertFileExists(Path::join($real, "level.dat"));
	}

	#[DataProvider("linkKindProvider")]
	public function testABackupDestinationThatIsALinkIsRefused(string $kind) : void{
		mkdir(Path::join($this->dir, "backups", "worlds"), 0777, true);
		$this->link($kind, $this->victim, Path::join($this->dir, "backups", "worlds", "w"));
		self::assertStringContainsString("backups/worlds/w", $this->refusal(true));
		$this->assertVictimUntouched();
	}

	#[DataProvider("linkKindProvider")]
	public function testUpstreamsOtherOldFormatsAreCheckedToo(string $kind) : void{
		foreach(["mcregion" => "mcr", "pmanvil" => "mcapm"] as $format => $extension){
			$world = Path::join($this->worlds, $format);
			mkdir(Path::join($world, "region"), 0777, true);
			file_put_contents(Path::join($world, "level.dat"), "");
			file_put_contents(Path::join($world, "region", "r.0.0.$extension"), "");
			$this->link($kind, $this->victim, $world . "_converted");
			self::assertStringContainsString("{$format}_converted", $this->refusal(false, $format, $world), $format);
		}
		$this->assertVictimUntouched();
	}

	#[DataProvider("linkKindProvider")]
	public function testOldAnvilWorldsWithTheImportSwitchedOffAreCheckedToo(string $kind) : void{
		$legacy = Path::join($this->worlds, "legacy");
		JavaWorldBuilder::writeWorld($legacy, [], 1343); //Java 1.12.2
		file_put_contents(Path::join($legacy, "region", "r.0.0.mca"), "");
		self::assertInstanceOf(Anvil::class, self::provider(false)->fromPath($legacy . "/", \GlobalLogger::get()), "a plain old world still opens with upstream's provider");

		$this->link($kind, $this->victim, Path::join($legacy, "region", "x"));
		self::assertStringContainsString("The world folder \"legacy\" contains", $this->refusal(false, path: $legacy));
	}

	public function testAPlainWorldWithoutLeftoversIsAccepted() : void{
		self::assertNull(JavaWorldFormats::findConversionProblem($this->world . "/"));
		mkdir($this->world . "_converted");
		file_put_contents(Path::join($this->world . "_converted", "half-written"), "x");
		mkdir(Path::join($this->dir, "backups", "worlds", "w"), 0777, true);
		self::assertNull(JavaWorldFormats::findConversionProblem($this->world), "a leftover plain folder is deleted by the converter as before; a plain backup folder makes it pick another name");
		self::assertTrue(is_dir($this->world . "_converted") && !is_link($this->world . "_converted"));
	}
}
