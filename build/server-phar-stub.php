<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\server_phar_stub;

use function clearstatcache;
use function copy;
use function define;
use function dirname;
use function disk_free_space;
use function fclose;
use function fflush;
use function flock;
use function fopen;
use function function_exists;
use function fwrite;
use function getenv;
use function getmypid;
use function hrtime;
use function ini_get;
use function is_dir;
use function is_file;
use function is_writable;
use function mkdir;
use function number_format;
use function putenv;
use function str_replace;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use const DIRECTORY_SEPARATOR;
use const INF;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

/**
 * Finds the appropriate tmp directory to store the decompressed phar cache, accounting for potential file name
 * collisions.
 */
function preparePharCacheDirectory() : string{
	clearstatcache();

	$i = 0;
	do{
		$tmpPath = sys_get_temp_dir() . '/PocketMine-Fenix-phar-cache.' . $i;
		$i++;
	}while(is_file($tmpPath));
	if(!@mkdir($tmpPath) && !is_dir($tmpPath)){
		throw new \RuntimeException("Failed to create temporary directory $tmpPath. Please ensure the disk has enough space and that the current user has permission to write to this location.");
	}

	return $tmpPath;
}

/**
 * Deletes caches left behind by previous server instances.
 * This ensures that the tmp directory doesn't get flooded by servers crashing in restart loops.
 */
function cleanupPharCache(string $tmpPath) : void{
	clearstatcache();

	/** @var string[] $matches */
	foreach(new \RegexIterator(
		new \FilesystemIterator(
			$tmpPath,
			\FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS
		),
		'/(.+)\.lock$/',
		\RegexIterator::GET_MATCH
	) as $matches){
		$lockFilePath = $matches[0];
		$baseTmpPath = $matches[1];

		$file = @fopen($lockFilePath, "rb");
		if($file === false){
			//another process probably deleted the lock file already
			continue;
		}

		if(flock($file, LOCK_EX | LOCK_NB)){
			//this tmpfile is no longer in use
			flock($file, LOCK_UN);
			fclose($file);

			unlink($lockFilePath);
			unlink($baseTmpPath . ".tar");
			unlink($baseTmpPath);
			if(is_file($baseTmpPath . ".phar")){ //PocketMine-Fenix: left when unpacking was interrupted
				unlink($baseTmpPath . ".phar");
			}
			echo "Deleted stale phar cache at $baseTmpPath\n";
		}else{
			$pid = stream_get_contents($file);
			fclose($file);

			echo "Phar cache at $baseTmpPath is still in use by PID $pid\n";
		}
	}
}

function convertPharToTar(string $tmpName, string $pharPath) : string{
	$tmpPharPath = $tmpName . ".phar";
	copy($pharPath, $tmpPharPath);

	$phar = new \Phar($tmpPharPath);
	//phar requires phar.readonly=0, and zip doesn't support disabling compression - tar is the only viable option
	//we don't need phar anyway since we don't need to directly execute the file, only require files from inside it
	$phar->convertToData(\Phar::TAR, \Phar::NONE);
	unset($phar);
	\Phar::unlinkArchive($tmpPharPath);

	return $tmpName . ".tar";
}

/**
 * Locks a phar tmp cache to prevent it from being deleted by other server instances.
 * This code looks similar to Filesystem::createLockFile(), but we can't use that because it's inside the compressed
 * phar.
 */
function lockPharCache(string $lockFilePath) : void{
	//this static variable will keep the file(s) locked until the process ends
	static $lockFiles = [];

	$lockFile = fopen($lockFilePath, "wb");
	if($lockFile === false){
		throw new \RuntimeException("Failed to open temporary file");
	}
	flock($lockFile, LOCK_EX); //this tells other server instances not to delete this cache file
	fwrite($lockFile, (string) getmypid()); //maybe useful for debugging
	fflush($lockFile);
	$lockFiles[$lockFilePath] = $lockFile;
}

/**
 * Prepares a decompressed .tar of PocketMine-Fenix.phar in the system temp directory for loading code from.
 *
 * @return string path to the temporary decompressed phar (actually a .tar)
 */
function preparePharCache(string $tmpPath, string $pharPath) : string{
	clearstatcache();

	$tmpName = tempnam($tmpPath, "PMMP");
	if($tmpName === false){
		throw new \RuntimeException("Failed to create temporary file");
	}

	lockPharCache($tmpName . ".lock");
	return convertPharToTar($tmpName, $pharPath);
}

//PocketMine-Fenix: the data of every client version makes unpacking take about 260 MB, and hosting panels often give a
//100 MB temporary folder. Delete everything about FENIX_SPACE_* once the phar unpacks in less than that.
const FENIX_SPACE_WANTED = 350 * 1024 * 1024; //with less than this, look for a roomier folder
const FENIX_SPACE_NEEDED = 280 * 1024 * 1024; //with less than this, warn

/**
 * PocketMine-Fenix: bytes free in a folder, -1 if nothing can be written there, INF if the system does not say.
 */
function freeSpace(string $dir) : float{
	if(!is_dir($dir) || !is_writable($dir)){
		return -1;
	}
	//hosts may disable the function, which makes it undefined
	$free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
	return $free === false ? INF : $free;
}

/**
 * PocketMine-Fenix: picks where to unpack. A folder beside the phar replaces the temporary folder when the latter is
 * short of space or read-only and the former has more room. When neither has enough, it warns and tries anyway, because
 * some hosts report the free space wrongly.
 *
 * @param string|null $pharDir null if PHP's temporary folder cannot be changed
 * @phpstan-param \Closure(string) : float $freeSpace
 */
function chooseTmpDirectory(string $tmpDir, ?string $pharDir, \Closure $freeSpace) : string{
	$tmpFree = $freeSpace($tmpDir);
	if($tmpFree >= FENIX_SPACE_WANTED){
		return $tmpDir;
	}
	$pharFree = $pharDir === null ? -1 : $freeSpace($pharDir);
	$chosen = $pharDir !== null && $pharFree > $tmpFree ? $pharDir . "/phar-cache" : $tmpDir;
	if(($chosen === $tmpDir ? $tmpFree : $pharFree) < FENIX_SPACE_NEEDED){
		$describe = fn(float $free) : string => $free < 0 ? "not writable" : number_format($free / 1024 / 1024) . " MB free";
		echo "Warning: PocketMine-Fenix needs about " . (FENIX_SPACE_NEEDED / 1024 / 1024) . " MB of free space to unpack itself. " .
			"Temporary folder $tmpDir: " . $describe($tmpFree) . ". " .
			($pharDir === null ?
				"If it does not start, free up space there, or change sys_temp_dir in php.ini.\n" :
				"Folder of the phar $pharDir: " . $describe($pharFree) . ". If it does not start, free up space in one of them.\n");
	}
	return $chosen;
}

/**
 * PocketMine-Fenix: points PHP's temporary folder beside the phar if needed. PHP looks that folder up once and then
 * remembers it, so this has to run before anything creates a temporary file (converting the phar does).
 */
function useTmpDirectoryWithRoom(string $pharPath) : void{
	$windows = DIRECTORY_SEPARATOR === "\\";
	$variable = $windows ? "TMP" : "TMPDIR";
	$ini = (string) ini_get("sys_temp_dir"); //wins over the environment and cannot be changed while running
	$tmpDir = $ini;
	if($tmpDir === ""){
		$tmpDir = (string) getenv($variable);
		if($tmpDir === ""){
			$tmpDir = $windows ? (string) getenv("TEMP") : "/tmp";
		}
	}
	$pharDir = dirname($pharPath);
	$cleanup = function(string $parent) : void{
		if(is_dir($cache = "$parent/PocketMine-Fenix-phar-cache.0")){
			cleanupPharCache($cache);
		}
	};
	//our own leftovers must not count as used space
	$cleanup("$pharDir/phar-cache");
	if(freeSpace($tmpDir) < FENIX_SPACE_WANTED){
		$cleanup($tmpDir);
	}

	$canChange = $ini === "" && function_exists('putenv'); //hosts may disable putenv()
	$chosen = chooseTmpDirectory($tmpDir, $canChange ? $pharDir : null, fn(string $dir) => freeSpace($dir));
	if($chosen === $tmpDir){
		return;
	}
	if(!@mkdir($chosen) && !is_dir($chosen)){
		throw new \RuntimeException("Failed to create directory $chosen");
	}
	putenv("$variable=$chosen");
	echo "The temporary folder $tmpDir is short of space or not writable, unpacking into $chosen instead\n";
}

useTmpDirectoryWithRoom(__FILE__); //PocketMine-Fenix: before the first use of the temporary folder
$tmpDir = preparePharCacheDirectory();
cleanupPharCache($tmpDir);
echo "Preparing PocketMine-Fenix.phar decompressed cache...\n";
$start = hrtime(true);
$cacheName = preparePharCache($tmpDir, __FILE__);
//PocketMine-Fenix: TrialStart looks for "Cache ready at " in this line
echo "Cache ready at $cacheName in " . number_format((hrtime(true) - $start) / 1e9, 2) . "s\n";

define('pocketmine\ORIGINAL_PHAR_PATH', __FILE__);
require 'phar://' . str_replace(DIRECTORY_SEPARATOR, '/', $cacheName) . '/src/PocketMine.php';
