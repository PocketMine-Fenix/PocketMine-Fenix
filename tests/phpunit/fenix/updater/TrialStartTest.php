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
use pocketmine\utils\Filesystem;
use function bin2hex;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function stream_get_contents;
use function sys_get_temp_dir;
use function var_export;
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;

/**
 * Tries small PHP scripts in place of a release phar.
 */
final class TrialStartTest extends TestCase{
	private string $dir;
	private string $folder;

	protected function setUp() : void{
		//a server folder name that PHP's ini parser would choke on if the path were not quoted
		$this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix trial (1) it's \$HOME; & " . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->folder = $this->dir . DIRECTORY_SEPARATOR . "PocketMine-Fenix.trial";
	}

	protected function tearDown() : void{
		Filesystem::recursiveUnlink($this->dir);
	}

	private function script(string $code) : string{
		$path = $this->dir . DIRECTORY_SEPARATOR . "PocketMine-Fenix.phar.new";
		file_put_contents($path, "<?php\n" . $code);
		return $path;
	}

	public function testAVersionThatStartsIsAccepted() : void{
		$seen = var_export($this->dir . DIRECTORY_SEPARATOR . "seen.txt", true);
		//like the phar stub: extra lines on the output, and files left in the temporary folder
		$script = $this->script("echo \"Preparing cache...\\n\";
			mkdir(sys_get_temp_dir() . '/cache');
			file_put_contents(sys_get_temp_dir() . '/cache/server.tar', 'x');
			file_put_contents($seen, sys_get_temp_dir() . '|' . implode(' ', array_slice(\$argv, 1)));
			fwrite(STDERR, \"a warning\\n\");");

		$trial = new TrialStart();
		$trial->run($script, $this->folder);

		self::assertNull($trial->getWarning());
		self::assertSame($this->folder . "|--version", file_get_contents($this->dir . DIRECTORY_SEPARATOR . "seen.txt"));
		self::assertDirectoryDoesNotExist($this->folder);
	}

	public function testAVersionThatExitsWithAnErrorIsRefusedWithItsLastLines() : void{
		$script = $this->script("for(\$i = 1; \$i <= 30; ++\$i){ echo \"line \$i\\n\\n\"; } fwrite(STDERR, \"missing extension\\n\"); exit(1);");

		try{
			(new TrialStart())->run($script, $this->folder);
			self::fail("exit code 1 must refuse the update");
		}catch(UpdateException $e){
			self::assertStringContainsString("exit code 1", $e->getMessage());
			self::assertStringContainsString("nothing was changed", $e->getMessage());
			self::assertStringContainsString("line 30\nmissing extension", $e->getMessage());
			self::assertStringNotContainsString("line 20\n", $e->getMessage(), "only the last lines");
		}
		self::assertDirectoryDoesNotExist($this->folder);
	}

	public function testAVersionThatDoesNotFinishInTimeIsOnlyAWarning() : void{
		$script = $this->script("file_put_contents(sys_get_temp_dir() . '/partial', 'x'); sleep(60); exit(1);");

		$start = hrtime(true);
		$trial = new TrialStart(1);
		$trial->run($script, $this->folder);

		self::assertLessThan(30, (hrtime(true) - $start) / 1_000_000_000, "the other process must be stopped");
		self::assertStringContainsString("did not finish within 1 seconds", (string) $trial->getWarning());
		self::assertDirectoryDoesNotExist($this->folder);
	}

	public function testAFolderWithPharInItsNameIsOnlyAWarning() : void{
		//a real release phar fails there through no fault of its own, so it is not even started
		mkdir($this->dir . DIRECTORY_SEPARATOR . "my server.phar");
		$folder = $this->dir . DIRECTORY_SEPARATOR . "my server.phar" . DIRECTORY_SEPARATOR . "PocketMine-Fenix.trial";

		$trial = new TrialStart();
		$trial->run($this->script("exit(1);"), $folder);

		self::assertStringContainsString("\".phar\" in its name", (string) $trial->getWarning());
		self::assertDirectoryDoesNotExist($folder);
	}

	public function testAPhpThatCannotBeStartedIsOnlyAWarning() : void{
		$trial = new TrialStart(phpBinary: $this->dir . DIRECTORY_SEPARATOR . "no-php-here");
		$trial->run($this->script("exit(1);"), $this->folder);

		self::assertStringContainsString("could not be started", (string) $trial->getWarning());
		self::assertDirectoryDoesNotExist($this->folder);
	}

	public function testWithProcOpenDisabledThereIsOnlyAWarning() : void{
		$autoload = var_export(dirname(__DIR__, 4) . "/vendor/autoload.php", true);
		$script = var_export($this->script("exit(1);"), true);
		$folder = var_export($this->folder, true);
		$runner = $this->dir . DIRECTORY_SEPARATOR . "runner.php";
		file_put_contents($runner, "<?php
			require $autoload;
			\$trial = new pocketmine\\fenix\\updater\\TrialStart();
			\$trial->run($script, $folder);
			echo \$trial->getWarning();");

		$process = proc_open([PHP_BINARY, "-d", "disable_functions=proc_open", $runner], [1 => ["pipe", "w"]], $pipes);
		self::assertTrue(is_resource($process));
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		self::assertSame(0, proc_close($process), $output);
		self::assertStringContainsString("disable_functions", $output);
		self::assertDirectoryDoesNotExist($this->folder);
	}
}
