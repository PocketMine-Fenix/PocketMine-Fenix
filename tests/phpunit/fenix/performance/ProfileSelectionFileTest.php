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
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;
use const GLOB_BRACE;

/**
 * Selecting a profile on a running server must change only the performance-profile line of server.properties.
 */
class ProfileSelectionFileTest extends TestCase{
	private string $dir;
	private string $file;

	protected function setUp() : void{
		PerformanceProfileRegistry::reset();
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-selection-test-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
		$this->file = Path::join($this->dir, "server.properties");
	}

	protected function tearDown() : void{
		$files = glob(Path::join($this->dir, "{,.}*"), GLOB_BRACE);
		foreach($files === false ? [] : $files as $file){
			if(is_file($file)){
				unlink($file);
			}
		}
		rmdir($this->dir);
	}

	private const ORIGINAL = "#Properties Config file\r\n# my own comment\r\nmotd=My server\r\nmax-players=40\r\nview-distance=12\r\n";

	public function testAddReplaceAndRemoveKeepEverythingElse() : void{
		file_put_contents($this->file, self::ORIGINAL);

		PerformanceProfiles::selectInFile($this->file, "survival");
		self::assertSame(self::ORIGINAL . "performance-profile=survival\r\n", file_get_contents($this->file));
		self::assertSame("survival", ProfileSelectionFile::read($this->file));

		// the owner edits the file by hand while the server runs: that edit must survive the next change
		file_put_contents($this->file, "#Properties Config file\r\n# my own comment\r\nmotd=Edited in the panel\r\nperformance-profile=survival\r\nmax-players=60\r\n");
		PerformanceProfiles::selectInFile($this->file, "lobby");
		self::assertSame("#Properties Config file\r\n# my own comment\r\nmotd=Edited in the panel\r\nperformance-profile=lobby\r\nmax-players=60\r\n", file_get_contents($this->file));

		PerformanceProfiles::selectInFile($this->file, "none");
		self::assertSame("#Properties Config file\r\n# my own comment\r\nmotd=Edited in the panel\r\nmax-players=60\r\n", file_get_contents($this->file));
		self::assertNull(ProfileSelectionFile::read($this->file));
	}

	public function testDuplicateLinesAreCollapsedAndLfIsKept() : void{
		file_put_contents($this->file, "motd=x\nperformance-profile=lobby\n performance-profile = minigames\n");
		ProfileSelectionFile::write($this->file, "survival");
		self::assertSame("motd=x\nperformance-profile=survival\n", file_get_contents($this->file));
	}

	public function testUnknownProfileIsRefusedAndNothingIsWritten() : void{
		file_put_contents($this->file, self::ORIGINAL);
		try{
			PerformanceProfiles::selectInFile($this->file, "turbo");
			self::fail("an unknown profile must be refused");
		}catch(\InvalidArgumentException){
			//expected
		}
		self::assertSame(self::ORIGINAL, file_get_contents($this->file));
	}
}
