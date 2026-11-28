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

namespace pocketmine\fenix\updater;

use function basename;
use function dirname;
use function hash_equals;
use function hash_file;
use function is_file;
use function rename;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * PocketMine-Fenix: a verified release phar waiting next to the installed one (PocketMine-Fenix.phar.new),
 * written by the background pre-download or by /updatepm, and swapped in by /updatepm.
 */
final class PendingUpdate{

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
		try{
			ReleaseDownloader::verifyPhar($pending, $release->tag);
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
	 * Background pre-download: makes the pending file the verified phar of $release, holding the update lock.
	 *
	 * @throws UpdateException
	 */
	public function predownload(ReleaseDownloader $downloader, GitHubRelease $release) : void{
		UpdateLock::run($this->installedPhar, fn() => $this->prepare($downloader, $release));
	}

	/**
	 * /updatepm: downloads (or reuses) the verified phar of $release and swaps it in, holding the update lock.
	 *
	 * @throws UpdateException
	 */
	public function install(ReleaseDownloader $downloader, GitHubRelease $release) : void{
		UpdateLock::run($this->installedPhar, function() use ($downloader, $release) : void{
			$this->prepare($downloader, $release);
			$this->swap();
		});
	}

	/**
	 * Called once the server has started successfully: the previous version kept by swap() is no longer needed.
	 * Returns whether a backup was removed.
	 */
	public function removePreviousAfterSuccessfulStart() : bool{
		$previous = $this->previousPath();
		return is_file($previous) && @unlink($previous);
	}

	/**
	 * Replaces the installed phar with the pending one, keeping the installed one as .old until the next successful
	 * start (see removePreviousAfterSuccessfulStart()). Call with the update lock held.
	 *
	 * @throws UpdateException
	 */
	public function swap() : void{
		$installed = $this->installedPhar;
		$previous = $this->previousPath();
		if(is_file($previous) && !@unlink($previous)){
			throw new UpdateException("Could not remove the old backup $previous");
		}
		if(!@rename($installed, $previous)){
			throw new UpdateException("Could not move $installed aside");
		}
		if(!@rename($this->pendingPath(), $installed)){
			@rename($previous, $installed); //roll back
			throw new UpdateException("Could not move the new version into place");
		}
	}
}
