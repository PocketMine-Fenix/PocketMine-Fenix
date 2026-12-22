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

namespace pocketmine\fenix\multiversion\smoke;

use Symfony\Component\Filesystem\Path;
use function array_filter;
use function array_merge;
use function array_slice;
use function array_values;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function fwrite;
use function implode;
use function microtime;
use function mkdir;
use function preg_match;
use function preg_match_all;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function usleep;
use const PHP_BINARY;
use const PHP_EOL;
use const PHP_INT_MAX;

/**
 * A server started from source or from a phar for one of the smoke scripts (boot-smoke-test.php, join-simulation-test.php), with its
 * own data directory. Only the process started here is ever stopped. Not autoloaded: the scripts require this file,
 * because they also run after "composer install --no-dev".
 */
final class SmokeServer{
	private ?int $exitCode = null;

	/**
	 * @param resource   $process
	 * @param resource[] $pipes
	 */
	private function __construct(
		private $process,
		private array $pipes,
		private string $dataDir
	){}

	/**
	 * @param string[] $options         extra command line options
	 * @param string   $phar            start this phar instead of the source tree
	 * @param bool     $enableDevBuilds a release build must not need it
	 * @phpstan-param list<string> $options
	 *
	 * @return self|null null if the process could not be started
	 */
	public static function start(string $root, string $dataDir, string $pluginsDir, int $port, array $options, ?string $phar = null, bool $enableDevBuilds = true) : ?self{
		@mkdir($dataDir, 0777, true);
		$stdout = Path::join($dataDir, "stdout.log");
		$command = array_merge([
			PHP_BINARY,
			$phar ?? Path::join($root, "src", "PocketMine.php"),
			"--no-wizard",
			"--disable-ansi",
			"--disable-readline",
			"--data=$dataDir",
			"--plugins=$pluginsDir",
			"--server-port=$port",
			"--enable-ipv6=off",
			"--anonymous-statistics.enabled=0",
			"--auto-report.enabled=0",
			"--auto-updater.enabled=0",
		], $options);
		if($enableDevBuilds){
			$command[] = "--settings.enable-dev-builds=1";
		}
		$process = proc_open($command, [
			0 => ["pipe", "r"],
			1 => ["file", $stdout, "w"],
			2 => ["file", $stdout, "a"],
		], $pipes, $root);
		return $process === false ? null : new self($process, $pipes, $dataDir);
	}

	/**
	 * Polls a file until $pattern matches, the timeout expires or $alive() returns false.
	 *
	 * @phpstan-param \Closure() : bool $alive
	 */
	public static function waitForPattern(string $file, string $pattern, float $timeoutSeconds, \Closure $alive) : ?string{
		$deadline = microtime(true) + $timeoutSeconds;
		while(microtime(true) < $deadline){
			if(file_exists($file)){
				$contents = (string) file_get_contents($file);
				if(preg_match($pattern, $contents, $m) === 1){
					return $m[1] ?? $m[0];
				}
			}
			if(!$alive()){
				return null;
			}
			usleep(200_000);
		}
		return null;
	}

	public function isAlive() : bool{
		//before PHP 8.3, proc_get_status() reports the real exit code only on the first call after the process ended
		if($this->exitCode !== null){
			return false;
		}
		$status = proc_get_status($this->process);
		if(!$status["running"]){
			$this->exitCode = $status["exitcode"];
			return false;
		}
		return true;
	}

	public function waitForOutput(string $pattern, float $timeoutSeconds) : ?string{
		return self::waitForPattern(Path::join($this->dataDir, "stdout.log"), $pattern, $timeoutSeconds, fn() => $this->isAlive());
	}

	/**
	 * Waits for the server to end by itself.
	 */
	public function waitForExit(float $timeoutSeconds) : bool{
		$deadline = microtime(true) + $timeoutSeconds;
		while($this->isAlive() && microtime(true) < $deadline){
			usleep(200_000);
		}
		return !$this->isAlive();
	}

	/**
	 * Types "stop" on the console and waits.
	 */
	public function stop(float $timeoutSeconds) : bool{
		fwrite($this->pipes[0], "stop" . PHP_EOL);
		fclose($this->pipes[0]);
		unset($this->pipes[0]);
		return $this->waitForExit($timeoutSeconds);
	}

	public function kill() : void{
		//SIGKILL: the server handles SIGTERM itself, so a hung one survives it (ignored on Windows)
		proc_terminate($this->process, 9);
	}

	/**
	 * Releases the process handle and returns the exit code. Only call this once the server has ended.
	 */
	public function close() : ?int{
		foreach($this->pipes as $pipe){
			fclose($pipe);
		}
		$this->pipes = [];
		proc_close($this->process);
		return $this->exitCode;
	}

	public function output() : string{
		return (string) @file_get_contents(Path::join($this->dataDir, "stdout.log"));
	}

	public function outputTail(int $lines = 40) : string{
		return implode(PHP_EOL, array_slice(explode("\n", $this->output(), PHP_INT_MAX), -$lines));
	}

	public function log() : string{
		$serverLog = Path::join($this->dataDir, "server.log");
		return file_exists($serverLog) ? (string) @file_get_contents($serverLog) : $this->output();
	}

	/**
	 * ERROR and worse log lines.
	 *
	 * @param bool $withoutNetherNet tolerate the documented startup errors of a server without the NetherNet transport
	 *                               (src/fenix/network/NetherNetCheck.php)
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function errorLines(bool $withoutNetherNet) : array{
		preg_match_all('/^.*\/(ERROR|CRITICAL|EMERGENCY|ALERT)\]:.*$/m', $this->log(), $matches);
		$errorLines = $matches[0];
		if($withoutNetherNet){
			$expected = ["NetherNet transport is not running", "connect only through NetherNet", "Use a PHP binary that ships ext-webrtc"];
			$errorLines = array_values(array_filter($errorLines, function(string $line) use ($expected) : bool{
				foreach($expected as $needle){
					if(str_contains($line, $needle)){
						return false;
					}
				}
				return true;
			}));
		}
		return $errorLines;
	}
}
