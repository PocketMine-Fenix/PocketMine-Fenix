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

use pocketmine\utils\Filesystem;
use function addcslashes;
use function array_slice;
use function fclose;
use function file_get_contents;
use function filesize;
use function fopen;
use function function_exists;
use function hrtime;
use function implode;
use function is_file;
use function is_string;
use function max;
use function mkdir;
use function php_ini_loaded_file;
use function preg_split;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function usleep;
use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const PREG_SPLIT_NO_EMPTY;

/**
 * PocketMine-Fenix: starts a downloaded release once with --version, using the PHP that runs this server, before it
 * replaces the installed phar. A release that needs a newer PHP or an extension this PHP does not have exits with an
 * error there (src/PocketMine.php checks both before it handles --version) instead of at the next start.
 *
 * Only an error from the new version refuses the update. When the trial itself cannot be done, the update goes ahead
 * with a warning: see getWarning().
 *
 * Blocks while the other process runs: call it from an AsyncTask, never on the main thread.
 */
final class TrialStart{
	public const TIMEOUT_SECONDS = 90;

	private const SHOWN_OUTPUT_LINES = 10;
	private const SIGKILL = 9;
	/** Printed by build/server-phar-stub.php when the release has unpacked itself and its own code starts. */
	private const UNPACKED_LINE = "Cache ready at ";

	private ?string $warning = null;

	public function __construct(
		private float $timeoutSeconds = self::TIMEOUT_SECONDS,
		private string $phpBinary = PHP_BINARY
	){}

	/**
	 * Why the last run() could not tell whether the new version starts, or null if it could.
	 */
	public function getWarning() : ?string{
		return $this->warning;
	}

	/**
	 * @param string $folder for the temporary files of the new version; created here and removed again. Not the system
	 *                       temp folder, which may be too small for a second copy of the server while this one runs.
	 *
	 * @throws UpdateException if the new version does not start
	 */
	public function run(string $phar, string $folder) : void{
		$this->warning = null;
		if(!function_exists("proc_open") || !function_exists("proc_get_status") || !function_exists("proc_terminate") || !function_exists("proc_close")){
			$this->warning = "PHP does not allow starting programs (disable_functions in php.ini)";
			return;
		}
		//PHP's phar extension takes a folder like this for an archive, so a release phar whose temporary files are
		//under it fails although it runs fine. Can go when PHP no longer does that.
		if(str_contains($folder, ".phar")){
			$this->warning = "the server is in a folder with \".phar\" in its name";
			return;
		}
		self::removeFolder($folder);
		if(!@is_file($this->phpBinary) || !@mkdir($folder)){
			$this->warning = "it could not be started";
			return;
		}
		try{
			$this->runIn($phar, $folder);
		}finally{
			self::removeFolder($folder);
		}
	}

	/**
	 * @throws UpdateException
	 */
	private function runIn(string $phar, string $folder) : void{
		$log = $folder . DIRECTORY_SEPARATOR . "output.txt";
		$command = [$this->phpBinary];
		if(($ini = php_ini_loaded_file()) !== false){
			//the server may have been started with -c
			$command[] = "-c";
			$command[] = $ini;
		}
		//quoted for PHP's ini parser: a folder name like "server (1)" is a syntax error otherwise
		$command[] = "-d";
		$command[] = "sys_temp_dir=\"" . addcslashes($folder, "\\\"$") . "\"";
		$command[] = $phar;
		$command[] = "--version";

		//no shell; the output goes to a file because reading a pipe cannot be given a time limit on Windows
		$output = @fopen($log, "wb");
		$process = $output !== false ? @proc_open($command, [0 => ["pipe", "r"], 1 => $output, 2 => $output], $pipes) : false;
		if($output !== false){
			fclose($output); //the other process has its own handle
		}
		if($process === false){
			$this->warning = "it could not be started";
			return;
		}
		fclose($pipes[0]);

		$deadline = hrtime(true) + (int) ($this->timeoutSeconds * 1_000_000_000);
		$status = proc_get_status($process);
		while($status["running"]){
			if(hrtime(true) > $deadline){
				proc_terminate($process, self::SIGKILL);
				proc_close($process);
				$this->warning = "it did not finish within " . $this->timeoutSeconds . " seconds";
				return;
			}
			usleep(50_000);
			$status = proc_get_status($process);
		}
		proc_close($process);

		if($status["signaled"] && $status["termsig"] === self::SIGKILL){
			//not the new version's doing: typically the system ran out of memory with two servers loaded
			$this->warning = "the system killed it, probably for lack of memory";
			return;
		}
		//a crash by another signal is the exit code a shell would report
		$exitCode = $status["signaled"] ? 128 + $status["termsig"] : $status["exitcode"];
		if($exitCode === 0){
			return;
		}
		if($exitCode === -1 && PHP_OS_FAMILY !== "Windows"){
			//PHP could not read how it ended; on Windows negative codes are real ones (native crashes)
			$this->warning = "the system did not say how it ended";
			return;
		}
		if(!str_contains((string) @file_get_contents($log, false, null, 0, 65536), self::UNPACKED_LINE)){
			//not a matter of PHP version or extensions: for example a full disk, or a folder name PHP cannot pass on
			$this->warning = "it could not unpack itself in the server folder (exit code $exitCode); check the free disk space";
			return;
		}
		throw new UpdateException("The new version does not start with this PHP (exit code $exitCode), so it was not installed and nothing was changed. Its last lines:\n" . self::lastLines($log));
	}

	private static function lastLines(string $log) : string{
		$size = is_file($log) ? (int) filesize($log) : 0;
		$tail = $size > 0 ? file_get_contents($log, false, null, max(0, $size - 8192)) : false;
		//one entry per line that is not blank
		$lines = is_string($tail) ? preg_split('/\s*[\r\n]+/', $tail, -1, PREG_SPLIT_NO_EMPTY) : false;
		if($lines === false || $lines === []){
			return "(it printed nothing)";
		}
		return implode("\n", array_slice($lines, -self::SHOWN_OUTPUT_LINES));
	}

	/**
	 * Best effort: a file that cannot be deleted now must not turn a good update into a failed one. PendingUpdate
	 * tries again at the next start.
	 */
	public static function removeFolder(string $folder) : void{
		try{
			Filesystem::recursiveUnlink($folder);
		}catch(\ErrorException){
			//see above
		}
	}
}
