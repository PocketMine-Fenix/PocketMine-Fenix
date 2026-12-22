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

use pocketmine\fenix\FenixVersion;
use pocketmine\utils\VersionString;
use function basename;
use function bin2hex;
use function clearstatcache;
use function dirname;
use function fclose;
use function filesize;
use function fopen;
use function hash_equals;
use function hash_file;
use function is_file;
use function is_int;
use function preg_match;
use function preg_quote;
use function random_bytes;
use function rename;
use function scandir;
use function str_starts_with;
use function stream_copy_to_stream;
use function strlen;
use function substr;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * PocketMine-Fenix: the files around the installed phar.
 *
 * - PocketMine-Fenix.phar.new: a verified release waiting to be installed (background download or /updatepm);
 * - PocketMine-Fenix.phar.old: the last version that actually ran before an update, kept for a manual rollback. It
 *   is never deleted automatically. It is only replaced when the installed file is the running release (or when
 *   there is no backup yet), so installing several updates without a restart keeps the version that last ran;
 * - PocketMine-Fenix.trial: temporary folder of TrialStart, only there while /updatepm tries a release;
 * - PocketMine-Fenix.phar.replaced-<8 hex>: Windows only, the running phar moved aside by swap(); deleted at the next
 *   start. If the server stops between the two renames of the Windows path, the start scripts put
 *   PocketMine-Fenix.phar.new (or the newest .replaced-*) back in place.
 */
final class PendingUpdate{
	public const INSTALLED = "installed";
	public const ALREADY_INSTALLED = "already-installed";

	public const REPLACED_SUFFIX = ".replaced-";

	/** @phpstan-var \Closure(string, string) : bool */
	private \Closure $rename;

	/**
	 * @param string $runningRelease Fenix release of the running server; only a file of that release may become the
	 *                               backup once a backup exists
	 * @phpstan-param (\Closure(string $from, string $to) : bool)|null $rename for tests; defaults to rename()
	 */
	public function __construct(
		private string $installedPhar,
		private string $runningRelease = FenixVersion::RELEASE,
		?\Closure $rename = null
	){
		$this->rename = $rename ?? static fn(string $from, string $to) : bool => @rename($from, $to);
	}

	public function installedPath() : string{
		return $this->installedPhar;
	}

	public function pendingPath() : string{
		return dirname($this->installedPhar) . DIRECTORY_SEPARATOR . basename($this->installedPhar, ".phar") . ".phar.new";
	}

	public function previousPath() : string{
		return $this->installedPhar . ".old";
	}

	public function trialFolderPath() : string{
		//no ".phar" in the name: the phar extension would read a path inside such a folder as a path inside a phar
		return dirname($this->installedPhar) . DIRECTORY_SEPARATOR . basename($this->installedPhar, ".phar") . ".trial";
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
	 * The Fenix release kept as the backup, or null if there is no backup that is a release phar.
	 */
	public function previousRelease() : ?string{
		return ReleaseDownloader::readRelease($this->previousPath());
	}

	/**
	 * The world storage version of the installed file (see FenixVersion::pharMetadata()), or null if it does not say.
	 */
	public function installedWorldVersion() : ?int{
		$version = ReleaseDownloader::readMetadata($this->installedPhar)["fenix_world_version"] ?? null;
		return is_int($version) ? $version : null;
	}

	/**
	 * Whether the pending file is exactly the given release (digest and embedded release number match).
	 */
	public function isPendingRelease(GitHubRelease $release) : bool{
		$pending = $this->pendingPath();
		if($release->pharSha256 === null || !is_file($pending)){
			return false;
		}
		$hash = @hash_file("sha256", $pending);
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
	 * if the installed file already is that release or a newer one.
	 *
	 * @return string|null null when the pending file is now $release, otherwise the installed release that made the
	 *                     download unnecessary
	 * @throws UpdateException
	 */
	public function predownload(ReleaseDownloader $downloader, GitHubRelease $release) : ?string{
		return UpdateLock::run($this->installedPhar, function() use ($downloader, $release) : ?string{
			$installed = $this->installedRelease();
			if($installed !== null && !self::isNewer($release->tag, $installed)){
				return $installed;
			}
			$this->prepare($downloader, $release);
			return null;
		});
	}

	/**
	 * /updatepm: installs $release, holding the update lock. If the installed file already is that release (an
	 * earlier /updatepm without a restart), nothing is touched. A release that is not newer than the installed file
	 * is refused. The downloaded release is started once ($trial) before anything is replaced; if it does not start, it
	 * is deleted and nothing changes.
	 *
	 * @return string self::INSTALLED or self::ALREADY_INSTALLED
	 * @throws UpdateException
	 */
	public function install(ReleaseDownloader $downloader, GitHubRelease $release, TrialStart $trial = new TrialStart()) : string{
		return UpdateLock::run($this->installedPhar, function() use ($downloader, $release, $trial) : string{
			$installed = $this->installedRelease();
			if($installed === $release->tag){
				return self::ALREADY_INSTALLED;
			}
			if($installed !== null && !self::isNewer($release->tag, $installed)){
				throw new UpdateException("The installed file already has release $installed, which is not older than " . $release->tag . "; nothing was changed");
			}
			$this->prepare($downloader, $release);
			try{
				$trial->run($this->pendingPath(), $this->trialFolderPath());
			}catch(UpdateException $e){
				@unlink($this->pendingPath());
				throw $e;
			}
			$this->swap();
			return self::INSTALLED;
		});
	}

	/**
	 * Replaces the installed phar with the pending one. Call with the update lock held.
	 *
	 * 1. Backup: if the installed file is the running release, or there is no backup yet, it is copied (not moved) to a
	 *    temporary file, flushed, checked for size and renamed to .old, replacing the previous backup in one step. Once a
	 *    backup exists, an installed file that never ran (an earlier /updatepm without a restart) or that is not a
	 *    release phar does not replace it.
	 * 2. The pending phar, already flushed to disk when it was downloaded, is renamed over the installed one, which
	 *    replaces it in one step (Linux, macOS).
	 * 3. Windows refuses to replace a file that a running server has open, but allows moving it: the running phar is
	 *    renamed to .replaced-<8 hex>, the new one takes its place, and the leftover is deleted at the next start
	 *    (removeLeftovers()). If the second rename fails, the first one is undone. If the process dies between the
	 *    two, the start scripts restore the installed file from .new (or the newest .replaced-*).
	 *
	 * @throws UpdateException
	 */
	public function swap() : void{
		$installed = $this->installedPhar;
		$pending = $this->pendingPath();
		if(!is_file($pending)){
			throw new UpdateException("There is no verified download to install");
		}

		$installedRelease = $this->installedRelease();
		if(!is_file($this->previousPath()) || ($installedRelease !== null && $installedRelease === $this->runningRelease)){
			$this->rotateBackup();
		}

		if(($this->rename)($pending, $installed)){
			return;
		}

		$aside = $installed . self::REPLACED_SUFFIX . bin2hex(random_bytes(4));
		if(!($this->rename)($installed, $aside)){
			throw new UpdateException("Could not replace $installed with the new version; the installed version was not changed");
		}
		if(!($this->rename)($pending, $installed)){
			if(!($this->rename)($aside, $installed)){
				throw new UpdateException("Could not move the new version into place, nor the old one back. Before restarting, rename " . basename($pending) . " (the new version) or " . basename($aside) . " (the old one) to " . basename($installed) . "; the start scripts do this by themselves");
			}
			throw new UpdateException("Could not replace $installed with the new version; the installed version was not changed");
		}
	}

	/**
	 * @throws UpdateException
	 */
	private function rotateBackup() : void{
		$backupTemp = ReleaseDownloader::tempPathFor($this->previousPath());
		try{
			self::copyFlushed($this->installedPhar, $backupTemp);
			if(!($this->rename)($backupTemp, $this->previousPath())){
				throw new UpdateException("Could not keep a backup of the installed version as " . $this->previousPath());
			}
		}finally{
			if(is_file($backupTemp)){
				@unlink($backupTemp);
			}
		}
	}

	/**
	 * Startup clean-up, holding the update lock (skipped if another process holds it): deletes running phars that
	 * swap() moved aside on Windows and temporary download files of an interrupted download or backup. Only names this
	 * class creates are matched, so nothing else next to the phar is touched.
	 *
	 * @return int how many files were removed
	 */
	public function removeLeftovers() : int{
		try{
			return UpdateLock::run($this->installedPhar, fn() : int => $this->removeLeftoversLocked());
		}catch(UpdateException){
			return 0;
		}
	}

	private function removeLeftoversLocked() : int{
		$dir = dirname($this->installedPhar);
		$entries = @scandir($dir);
		if($entries === false){
			return 0;
		}
		//left behind if the server stopped while /updatepm was trying a release
		TrialStart::removeFolder($this->trialFolderPath());
		$name = basename($this->installedPhar);
		$replacedPrefix = $name . self::REPLACED_SUFFIX;
		$tempPattern = '/^\.' . preg_quote($name, '/') . '\.(?:new|old)\.[0-9a-f]{12}\.download\.phar$/D';
		$removed = 0;
		foreach($entries as $entry){
			$leftover = (str_starts_with($entry, $replacedPrefix) && preg_match('/^[0-9a-f]{8}$/D', substr($entry, strlen($replacedPrefix))) === 1) ||
				preg_match($tempPattern, $entry) === 1;
			if($leftover && @unlink($dir . DIRECTORY_SEPARATOR . $entry)){
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Whether release tag $tag is newer than $than. Tags that cannot be compared count as not newer.
	 */
	public static function isNewer(string $tag, string $than) : bool{
		try{
			//compare() returns > 0 when the argument is newer
			return (new VersionString($than))->compare(new VersionString($tag)) > 0;
		}catch(\InvalidArgumentException){
			return false;
		}
	}

	/**
	 * Copies $from to $to and makes sure the copy is complete and on disk before it can replace a backup.
	 *
	 * @throws UpdateException
	 */
	private static function copyFlushed(string $from, string $to) : void{
		clearstatcache(true, $from);
		$expectedSize = @filesize($from);
		$in = @fopen($from, "rb");
		if($in === false || $expectedSize === false){
			throw new UpdateException("Could not read $from");
		}
		try{
			$out = @fopen($to, "xb");
			if($out === false){
				throw new UpdateException("Could not create $to (check folder permissions)");
			}
			try{
				$copied = stream_copy_to_stream($in, $out);
				if($copied === false || $copied !== $expectedSize){
					throw new UpdateException("Could not copy $from to $to (disk full?)");
				}
				ReleaseDownloader::flushToDisk($out, $to);
			}finally{
				$closed = fclose($out);
			}
			if(!$closed){
				throw new UpdateException("Could not finish writing $to (disk full?)");
			}
			clearstatcache(true, $to);
			if(@filesize($to) !== $expectedSize){
				throw new UpdateException("The copy of $from is incomplete (disk full?)");
			}
		}finally{
			fclose($in);
		}
	}
}
