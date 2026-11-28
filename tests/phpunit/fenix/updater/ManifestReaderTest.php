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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function pack;
use function random_bytes;
use function str_repeat;
use function strlen;
use function strpos;
use function substr;
use function substr_replace;
use function sys_get_temp_dir;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * ReleaseDownloader::readMetadata() reads the installed and pending phars without ext-phar (whose cache returns stale
 * data). It must accept the release phars ext-phar writes and nothing else.
 */
final class ManifestReaderTest extends TestCase{
	private string $path;

	protected function setUp() : void{
		$this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix-manifest-" . bin2hex(random_bytes(4)) . ".phar";
	}

	protected function tearDown() : void{
		@unlink($this->path);
	}

	private static function fixture() : string{
		return (string) file_get_contents(__DIR__ . "/fixtures/release-5.49.0.phar");
	}

	/**
	 * Offset of the manifest in the fixture: after "__HALT_COMPILER();" and the " ?>\r\n" that ext-phar writes.
	 */
	private static function manifestOffset(string $phar) : int{
		$token = strpos($phar, "__HALT_COMPILER();");
		self::assertNotFalse($token);
		$offset = $token + 18;
		self::assertSame(" ?>\r\n", substr($phar, $offset, 5));
		return $offset + 5;
	}

	private function read(string $bytes) : mixed{
		file_put_contents($this->path, $bytes);
		return ReleaseDownloader::readMetadata($this->path);
	}

	public function testAReleasePharIsRead() : void{
		self::assertSame(["fenix_release" => "5.49.0", "fenix_development_build" => false], $this->read(self::fixture()));
	}

	/**
	 * @return \Generator<string, array{\Closure(string, int) : string}>
	 */
	public static function malformedProvider() : \Generator{
		yield "no __HALT_COMPILER" => [fn(string $phar, int $m) : string => "<?php echo 'not a phar';"];
		yield "cut off in the fixed header" => [fn(string $phar, int $m) : string => substr($phar, 0, $m + 10)];
		yield "cut off in the metadata" => [fn(string $phar, int $m) : string => substr($phar, 0, $m + 30)];
		yield "API version 1.0" => [fn(string $phar, int $m) : string => substr_replace($phar, "\x10\x00", $m + 8, 2)];
		yield "API version 2.1" => [fn(string $phar, int $m) : string => substr_replace($phar, "\x21\x00", $m + 8, 2)];
		yield "archive compressed with gzip" => [fn(string $phar, int $m) : string => substr_replace($phar, pack("V", 0x00011000), $m + 10, 4)];
		yield "archive compressed with bzip2" => [fn(string $phar, int $m) : string => substr_replace($phar, pack("V", 0x00012000), $m + 10, 4)];
		yield "metadata longer than the manifest" => [fn(string $phar, int $m) : string => substr_replace($phar, pack("V", 0x10000), $m + 18, 4)];
		yield "manifest length too small for the metadata" => [fn(string $phar, int $m) : string => substr_replace($phar, pack("V", 20), $m, 4)];
		yield "alias longer than 64 KiB" => [fn(string $phar, int $m) : string => substr_replace($phar, pack("V", 70000), $m + 14, 4)];
		yield "huge manifest length" => [fn(string $phar, int $m) : string => substr_replace($phar, pack("V", 0x7fffffff), $m, 4)];
		yield "metadata that is not an array" => [fn(string $phar, int $m) : string => substr_replace(substr_replace($phar, pack("V", 4), $m + 18, 4), "i:1;", $m + 22, 0)];
		yield "gzip file" => [fn(string $phar, int $m) : string => "\x1f\x8b\x08\x00" . $phar];
		yield "bzip2 file" => [fn(string $phar, int $m) : string => "BZh91AY&SY" . $phar];
		yield "zip file" => [fn(string $phar, int $m) : string => "PK\x03\x04" . $phar];
		yield "tar file" => [fn(string $phar, int $m) : string => str_repeat("\0", 257) . "ustar\x0000" . $phar];
	}

	/**
	 * @phpstan-param \Closure(string, int) : string $corrupt
	 */
	#[DataProvider("malformedProvider")]
	public function testMalformedInputIsNotARelease(\Closure $corrupt) : void{
		$phar = self::fixture();
		$bytes = $corrupt($phar, self::manifestOffset($phar));
		self::assertNotSame($phar, $bytes);
		self::assertNull($this->read($bytes));
		self::assertNull(ReleaseDownloader::readRelease($this->path));
	}

	public function testAnArchiveIsRejectedBeforeExtPharOpensIt() : void{
		file_put_contents($this->path, "PK\x03\x04" . str_repeat("x", 100));
		$this->expectException(UpdateException::class);
		$this->expectExceptionMessageMatches('/compressed or zip\/tar archive/');
		ReleaseDownloader::verifyPhar($this->path, "5.49.0");
	}

	public function testTheFixtureLayoutIsWhatTheTestsAssume() : void{
		$phar = self::fixture();
		$m = self::manifestOffset($phar);
		self::assertSame("\x11\x00", substr($phar, $m + 8, 2), "API 1.1.0");
		self::assertGreaterThan($m + 22, strlen($phar));
	}
}
