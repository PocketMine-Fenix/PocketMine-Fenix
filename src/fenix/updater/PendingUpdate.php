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

use function basename;
use function bin2hex;
use function dirname;
use function fclose;
use function fopen;
use function glob;
use function hash_equals;
use function hash_file;
use function is_file;
use function random_bytes;
use function rename;
use function stream_copy_to_stream;
use function unlink;
use const DIRECTORY_SEPARATOR;
use const GLOB_NOSORT;

/**
 * PocketMine-Fenix: the files around the installed phar.
 *
 * - PocketMine-Fenix.phar.new: a verified release waiting to be installed (background download or /updatepm);
 * - PocketMine-Fenix.phar.old: a copy of the version that was installed before the last update. It is never deleted
 *   automatically; the next successful update replaces it. Rolling back means putting it back in place by hand.
 */
final class PendingUpdate{
	public const INSTALLED = "installed";
	public const ALREADY_INSTALLED = "already-installed";

	private const REPLACED_SUFFIX = ".replaced-";

	public function __construct(
		private string $installedPhar
	){}

	public function installedPath() : string{
		return $this->installedPhar;
	}

	public function pendingPath() : string{
		return dirname($this->installedPhar) . DIRECTORY_SEPARATOR . basename($this->installedPhar, ".phar") . ".phar.new";
	}

	public function previousPath() : string{
		return $this->installedPhar . ".old";
	}

	public function hasPendingFile() : bool{
		return is_file($this->pendingPath());
	}

	/**
	 * The Fenix release in the installed file, which may be newer than the running server after /updatepm.
	 */
	public function installedRelease() : ?string{
		return ReleaseDownloader::readRelease($this->installedPhar);
	}

	/**
	 * Whether the pending file is exactly the given release (digest and embedded release number match).
	 */
	public function isPendingRelease(GitHubRelease $release) : bool{
		$pending = $this->pendingPath();
		if($release->pharSha256 === null || !is_file($pending)){
			return false;
		}
		$hash = hash_file("sha256", $pending);
		if($hash === false || !hash_equals($release->pharSha256, $hash)){
			return false;
		}
		//the bytes are the release's (digest checked); only its metadata needs reading, without the phar cache
		try{
			ReleaseDownloader::checkMetadata(ReleaseDownloader::readMetadata($pending), $release->tag);
		}catch(UpdateException){
			return false;
		}
		return true;
	}

	/**
	 * Makes sure the pending file is the verified phar of $release, reusing an earlier download when it matches.
	 * A pending file of another release, or a damaged one, is replaced.
	 *
	 * @throws UpdateException
	 */
	public function prepare(ReleaseDownloader $downloader, GitHubRelease $release) : void{
		if($this->isPendingRelease($release)){
			return;
		}
		$downloader->downloadVerified($release, $this->pendingPath());
	}

	/**
	 * Background download: makes the pending file the verified phar of $release, holding the update lock. Does nothing
	 * if that release is already installed.
	 *
	 * @throws UpdateException
	 */
	public function predownload(ReleaseDownloader $downloader, GitHubRelease $release) : void{
		UpdateLock::run($this->installedPhar, function() use ($downloader, $release) : void{
			if($this->installedRelease() !== $release->tag){
				$this->prepare($downloader, $release);
			}
		});
	}

	/**
	 * /updatepm: installs $release, holding the update lock. If the installed file already is that release (an
	 * earlier /updatepm without a restart), nothing is touched, so the backup of the previous version survives.
	 *
	 * @return string self::INSTALLED or self::ALREADY_INSTALLED
	 * @throws UpdateException
	 */
	public function install(ReleaseDownloader $downloader, GitHubRelease $release) : string{
		return UpdateLock::run($this->installedPhar, function() use ($downloader, $release) : string{
			if($this->installedRelease() === $release->tag){
				return self::ALREADY_INSTALLED;
			}
			$this->prepare($downloader, $release);
			$this->swap();
			return self::INSTALLED;
		});
	}

	/**
	 * Replaces the installed phar with the pending one. Call with the update lock held.
	 *
	 * 1. The installed phar is copied (not moved) to a temporary file, flushed, and renamed to .old, replacing the
	 *    previous backup in one step.
	 * 2. The pending phar, already flushed to disk when it was downloaded, is renamed over the installed one, which
	 *    replaces it in one step (Linux, macOS).
	 * 3. Windows refuses to replace a file that a running server has open, but allows moving it: the running phar is
	 *    renamed to .replaced-*, the new one takes its place, and the leftover is deleted at the next start
	 *    (removeLeftovers()). If the second rename fails, the first one is undone.
	 *
	 * @throws UpdateException
	 */
	public function swap() : void{
		$installed = $this->installedPhar;
		$pending = $this->pendingPath();
		if(!is_file($pending)){
			throw new UpdateException("There is no verified download to install");
		}

		$backupTemp = ReleaseDownloader::tempPathFor($this->previousPath());
		try{
			self::copyFlushed($installed, $backupTemp);
			if(!@rename($backupTemp, $this->previousPath())){
				throw new UpdateException("Could not keep a backup of the installed version as " . $this->previousPath());
			}
		}finally{
			if(is_file($backupTemp)){
				@unlink($backupTemp);
			}
		}

		if(@rename($pending, $installed)){
			return;
		}

		$aside = $installed . self::REPLACED_SUFFIX . bin2hex(random_bytes(4));
		if(!@rename($installed, $aside)){
			throw new UpdateException("Could not replace $installed with the new version; the installed version was not changed");
		}
		if(!@rename($pending, $installed)){
			if(!@rename($aside, $installed)){
				throw new UpdateException("Could not move the new version into place, nor the old one back: copy " . basename($this->previousPath()) . " to " . basename($installed) . " before restarting");
			}
			throw new UpdateException("Could not replace $installed with the new version; the installed version was not changed");
		}
	}

	/**
	 * Deletes running phars that swap() moved aside on Windows; call at startup, when no process uses them any more.
	 *
	 * @return int how many files were removed
	 */
	public function removeLeftovers() : int{
		$removed = 0;
		$leftovers = glob($this->installedPhar . self::REPLACED_SUFFIX . "*", GLOB_NOSORT);
		foreach($leftovers === false ? [] : $leftovers as $leftover){
			if(@unlink($leftover)){
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * @throws UpdateException
	 */
	private static function copyFlushed(string $from, string $to) : void{
		$in = @fopen($from, "rb");
		if($in === false){
			throw new UpdateException("Could not read $from");
		}
		try{
			$out = @fopen($to, "xb");
			if($out === false){
				throw new UpdateException("Could not create $to (check folder permissions)");
			}
			try{
				if(stream_copy_to_stream($in, $out) === false){
					throw new UpdateException("Could not copy $from to $to (disk full?)");
				}
				ReleaseDownloader::flushToDisk($out, $to);
			}finally{
				$closed = fclose($out);
			}
			if(!$closed){
				throw new UpdateException("Could not finish writing $to (disk full?)");
			}
		}finally{
			fclose($in);
		}
	}
}
