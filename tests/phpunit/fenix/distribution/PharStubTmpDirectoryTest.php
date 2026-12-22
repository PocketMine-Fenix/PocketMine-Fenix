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

namespace pocketmine\fenix\distribution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function realpath;
use function str_replace;
use function stream_get_contents;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function var_export;
use const INF;
use const PHP_BINARY;

/**
 * build/server-phar-stub.php: where the phar unpacks itself when the temporary folder is too small (hosting panels).
 */
final class PharStubTmpDirectoryTest extends TestCase{
	private const STUB = __DIR__ . "/../../../../build/server-phar-stub.php";
	private const MB = 1024 * 1024;

	private string $dir;

	/**
	 * The stub runs the server when included, so only the part above the code that does that is loaded.
	 */
	private static function loadStubFunctions() : void{
		if(function_exists('pocketmine\server_phar_stub\chooseTmpDirectory')){
			return;
		}
		$code = (string) file_get_contents(self::STUB);
		$end = strpos($code, "\nuseTmpDirectoryWithRoom(__FILE__)");
		self::assertNotFalse($end);
		$file = Path::join(sys_get_temp_dir(), "fenix-stub-functions-" . bin2hex(random_bytes(6)) . ".php");
		file_put_contents($file, substr($code, 0, $end));
		require_once $file;
		(new Filesystem())->remove($file);
	}

	protected function setUp() : void{
		$dir = Path::join(sys_get_temp_dir(), "fenix-stub-test-" . bin2hex(random_bytes(6)));
		mkdir($dir);
		$this->dir = str_replace("\\", "/", (string) realpath($dir));
	}

	protected function tearDown() : void{
		(new Filesystem())->remove($this->dir);
	}

	/**
	 * @phpstan-return iterable<string, array{float, float, string}>
	 */
	public static function chosenFolderProvider() : iterable{
		yield "roomy temporary folder stays, whatever is beside the phar" => [350 * self::MB, 90_000 * self::MB, "/tmp"];
		yield "panel with a 100 MB temporary folder" => [100 * self::MB, 5000 * self::MB, "/srv/phar-cache"];
		yield "read-only temporary folder" => [-1, 5000 * self::MB, "/srv/phar-cache"];
		yield "one disk for both, enough to unpack" => [300 * self::MB, 300 * self::MB, "/tmp"];
		yield "folder of the phar is read-only" => [300 * self::MB, -1, "/tmp"];
		yield "free space unknown" => [INF, 5000 * self::MB, "/tmp"];
	}

	#[DataProvider("chosenFolderProvider")]
	public function testChosenFolder(float $tmpFree, float $pharFree, string $expected) : void{
		self::loadStubFunctions();
		$free = fn(string $dir) : float => $dir === "/tmp" ? $tmpFree : $pharFree;

		self::assertSame($expected, \pocketmine\server_phar_stub\chooseTmpDirectory("/tmp", "/srv", $free));
	}

	public function testErrorSaysHowMuchSpaceAndWhere() : void{
		self::loadStubFunctions();
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("needs about 280 MB of free space to unpack itself. Temporary folder /tmp: 100 MB free. Folder of the phar /srv: not writable.");

		\pocketmine\server_phar_stub\chooseTmpDirectory("/tmp", "/srv", fn(string $dir) : float => $dir === "/tmp" ? 100 * self::MB : -1);
	}

	public function testErrorWhenPhpIniFixesTheTemporaryFolder() : void{
		self::loadStubFunctions();
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("change sys_temp_dir in php.ini");

		\pocketmine\server_phar_stub\chooseTmpDirectory("/tmp", null, fn(string $dir) : float => 100 * self::MB);
	}

	/**
	 * Runs a real phar with the real stub. PHP remembers its temporary folder from the first time it needs it, so this
	 * also checks that the stub moves it early enough.
	 */
	public function testPharStartsWhenTheTemporaryFolderCannotBeUsed() : void{
		$phar = $this->dir . "/test.phar";
		$builder = $this->dir . "/build.php";
		file_put_contents($builder, '<?php
			$phar = new Phar(' . var_export($phar, true) . ');
			$phar->addFromString("src/PocketMine.php", \'<?php echo "temporary folder: ", sys_get_temp_dir(), PHP_EOL;\');
			$phar->compressFiles(Phar::GZ);
			$phar->setStub(file_get_contents(' . var_export(self::STUB, true) . ') . "\n__HALT_COMPILER();");');
		$this->runPhp(["-dphar.readonly=0", $builder]);

		//a folder that does not exist: nothing can be written there
		$broken = $this->dir . "/missing/tmp";
		$output = $this->runPhp([$phar], $broken);
		$cache = $this->dir . "/phar-cache";
		$normalized = str_replace("\\", "/", $output);

		self::assertStringContainsString("The temporary folder $broken is short of space or not writable, unpacking into $cache instead", $normalized);
		self::assertStringContainsString("temporary folder: $cache", $normalized);
		self::assertStringContainsString("Deleted stale phar cache", $this->runPhp([$phar], $broken));
	}

	/**
	 * @phpstan-param list<string> $arguments
	 */
	private function runPhp(array $arguments, ?string $temporaryFolder = null) : string{
		$env = getenv();
		if($temporaryFolder !== null){
			$env["TMPDIR"] = $env["TMP"] = $env["TEMP"] = $temporaryFolder;
		}
		$process = proc_open([PHP_BINARY, ...$arguments], [1 => ["pipe", "w"]], $pipes, dirname($this->dir), $env);
		self::assertNotFalse($process);
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		self::assertSame(0, proc_close($process), $output);
		return $output;
	}
}
