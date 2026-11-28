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

namespace pocketmine\fenix\updater;

use PHPUnit\Framework\TestCase;
use function basename;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rename;
use function rmdir;
use function scandir;
use function sort;
use function str_starts_with;
use function sys_get_temp_dir;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * The Windows path of PendingUpdate::swap() (the running phar cannot be replaced, only moved), with rename() replaced
 * so that each step can fail, and the start-up clean-up.
 */
final class PendingUpdateSwapTest extends TestCase{
	private string $dir;
	private string $installed;
	private string $oldPhar;
	private string $newPhar;

	protected function setUp() : void{
		//brackets and braces are glob metacharacters; the clean-up must not care
		$this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix [swap] {a,b} " . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->installed = $this->dir . DIRECTORY_SEPARATOR . "PocketMine-Fenix.phar";
		$this->oldPhar = (string) file_get_contents(__DIR__ . "/fixtures/release-5.49.0.phar");
		$this->newPhar = (string) file_get_contents(__DIR__ . "/fixtures/release-5.49.1.phar");
		file_put_contents($this->installed, $this->oldPhar);
	}

	protected function tearDown() : void{
		foreach($this->files() as $file){
			unlink($this->dir . DIRECTORY_SEPARATOR . $file);
		}
		if(is_dir($this->dir)){
			rmdir($this->dir);
		}
	}

	/**
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	private function files() : array{
		$files = [];
		$entries = scandir($this->dir);
		foreach($entries === false ? [] : $entries as $entry){
			if($entry !== "." && $entry !== ".."){
				$files[] = $entry;
			}
		}
		sort($files);
		return $files;
	}

	private function replacedFile() : ?string{
		foreach($this->files() as $file){
			if(str_starts_with($file, "PocketMine-Fenix.phar.replaced-")){
				return $file;
			}
		}
		return null;
	}

	/**
	 * A rename() that behaves like Windows with the server running: the installed phar cannot be replaced. $failMoves
	 * lists further renames (by [from basename prefix, to basename prefix]) that fail.
	 *
	 * @phpstan-param list<array{string, string}> $failMoves
	 * @phpstan-return \Closure(string, string) : bool
	 */
	private function windowsRename(array $failMoves = []) : \Closure{
		return function(string $from, string $to) use ($failMoves) : bool{
			$fromName = basename($from);
			$toName = basename($to);
			if($toName === "PocketMine-Fenix.phar" && is_file($to)){
				return false; //the running phar is open
			}
			foreach($failMoves as [$failFrom, $failTo]){
				if(str_starts_with($fromName, $failFrom) && str_starts_with($toName, $failTo)){
					return false;
				}
			}
			return @rename($from, $to);
		};
	}

	/**
	 * @phpstan-param \Closure(string, string) : bool $rename
	 */
	private function pendingUpdate(\Closure $rename) : PendingUpdate{
		$pending = new PendingUpdate($this->installed, "5.49.0", $rename);
		file_put_contents($pending->pendingPath(), $this->newPhar);
		return $pending;
	}

	public function testTheRunningPharIsMovedAsideAndRemovedAtTheNextStart() : void{
		$pending = $this->pendingUpdate($this->windowsRename());
		$pending->swap();

		self::assertSame($this->newPhar, file_get_contents($this->installed));
		self::assertSame($this->oldPhar, file_get_contents($pending->previousPath()));
		$replaced = $this->replacedFile();
		self::assertNotNull($replaced);
		self::assertSame(1, preg_match('/^PocketMine-Fenix\.phar\.replaced-[0-9a-f]{8}$/D', $replaced));
		self::assertFalse($pending->hasPendingFile());

		self::assertSame(1, (new PendingUpdate($this->installed))->removeLeftovers());
		self::assertSame(["PocketMine-Fenix.phar", "PocketMine-Fenix.phar.old", "PocketMine-Fenix.phar.update.lock"], $this->files());
	}

	public function testWhenTheRunningPharCannotBeMovedNothingChanges() : void{
		$pending = $this->pendingUpdate($this->windowsRename([["PocketMine-Fenix.phar", "PocketMine-Fenix.phar.replaced-"]]));
		try{
			$pending->swap();
			self::fail("swap() must fail");
		}catch(UpdateException $e){
			self::assertStringContainsString("the installed version was not changed", $e->getMessage());
		}
		self::assertSame($this->oldPhar, file_get_contents($this->installed));
		self::assertTrue($pending->hasPendingFile(), "the verified download is kept for the next attempt");
		self::assertNull($this->replacedFile());
	}

	public function testWhenTheNewPharCannotBeMovedInTheOldOneIsPutBack() : void{
		$pending = $this->pendingUpdate($this->windowsRename([["PocketMine-Fenix.phar.new", "PocketMine-Fenix.phar"]]));
		try{
			$pending->swap();
			self::fail("swap() must fail");
		}catch(UpdateException $e){
			self::assertStringContainsString("the installed version was not changed", $e->getMessage());
		}
		self::assertSame($this->oldPhar, file_get_contents($this->installed));
		self::assertTrue($pending->hasPendingFile());
		self::assertNull($this->replacedFile(), "the undo moved the running phar back");
	}

	public function testWhenBothTheMoveAndTheUndoFailTheMessageSaysHowToRecover() : void{
		$pending = $this->pendingUpdate($this->windowsRename([
			["PocketMine-Fenix.phar.new", "PocketMine-Fenix.phar"],
			["PocketMine-Fenix.phar.replaced-", "PocketMine-Fenix.phar"],
		]));
		try{
			$pending->swap();
			self::fail("swap() must fail");
		}catch(UpdateException $e){
			self::assertStringContainsString("rename PocketMine-Fenix.phar.new (the new version) or PocketMine-Fenix.phar.replaced-", $e->getMessage());
			self::assertStringContainsString("the start scripts do this by themselves", $e->getMessage());
		}
		//the state the start scripts recover from: no installed phar, both versions next to it
		self::assertFileDoesNotExist($this->installed);
		self::assertSame($this->newPhar, file_get_contents($pending->pendingPath()));
		$replaced = $this->replacedFile();
		self::assertNotNull($replaced);
		self::assertSame($this->oldPhar, file_get_contents($this->dir . DIRECTORY_SEPARATOR . $replaced));
	}

	public function testOnlyFilesTheUpdaterCreatesAreRemoved() : void{
		$leftovers = [
			"PocketMine-Fenix.phar.replaced-0123abcd",
			".PocketMine-Fenix.phar.new.0123456789ab.download.phar",
			".PocketMine-Fenix.phar.old.ba9876543210.download.phar",
		];
		$kept = [
			"PocketMine-Fenix.phar",
			"PocketMine-Fenix.phar.new",
			"PocketMine-Fenix.phar.old",
			"PocketMine-Fenix.phar.replaced-0123abc",
			"PocketMine-Fenix.phar.replaced-0123abcde",
			"PocketMine-Fenix.phar.replaced-0123abcg",
			"PocketMine-Fenix.phar.replaced-0123abcd.bak",
			"Other.phar.replaced-0123abcd",
			".PocketMine-Fenix.phar.new.0123.download.phar",
			".PocketMine-Fenix.phar.bak.0123456789ab.download.phar",
			"world.replaced-0123abcd",
		];
		foreach([...$leftovers, ...$kept] as $file){
			file_put_contents($this->dir . DIRECTORY_SEPARATOR . $file, "x");
		}

		self::assertSame(3, (new PendingUpdate($this->installed))->removeLeftovers());
		$expected = [...$kept, "PocketMine-Fenix.phar.update.lock"];
		sort($expected);
		self::assertSame($expected, $this->files());
	}

	public function testTheCleanUpWaitsForARunningUpdate() : void{
		file_put_contents($this->installed . ".replaced-0123abcd", "x");
		$lock = UpdateLock::acquire($this->installed);
		try{
			self::assertSame(0, (new PendingUpdate($this->installed))->removeLeftovers());
			self::assertFileExists($this->installed . ".replaced-0123abcd");
		}finally{
			$lock->release();
		}
		self::assertSame(1, (new PendingUpdate($this->installed))->removeLeftovers());
	}
}
