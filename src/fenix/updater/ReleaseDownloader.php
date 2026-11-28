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
use function bin2hex;
use function dirname;
use function fclose;
use function fflush;
use function fopen;
use function fwrite;
use function hash;
use function hash_equals;
use function is_array;
use function is_file;
use function is_string;
use function random_bytes;
use function rename;
use function strlen;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * PocketMine-Fenix: downloads a release phar and only keeps it if it is authentic and complete:
 * 1. the release must publish a SHA-256 digest for PocketMine-Fenix.phar, and the download must match it;
 * 2. the file must open as a phar (which also checks the phar's own signature);
 * 3. the phar's embedded Fenix release number must equal the release tag, and it must not be a development build.
 */
final class ReleaseDownloader{
	public const MIN_PHAR_SIZE = 1_000_000;
	public const MAX_PHAR_SIZE = 256 * 1024 * 1024;

	public function __construct(
		private ReleaseHttp $http,
		private int $minPharSize = self::MIN_PHAR_SIZE
	){}

	/**
	 * Downloads and verifies the release phar, then moves it to $destination (in the same directory, atomically).
	 *
	 * @throws UpdateException
	 */
	public function downloadVerified(GitHubRelease $release, string $destination) : void{
		if($release->pharUrl === null){
			throw new UpdateException("Release " . $release->tag . " has no " . GitHubRelease::PHAR_ASSET_NAME . " asset");
		}
		if($release->pharSha256 === null){
			throw new UpdateException("Release " . $release->tag . " does not publish a SHA-256 digest for " . GitHubRelease::PHAR_ASSET_NAME . "; refusing to install it");
		}
		$data = $this->http->get($release->pharUrl, [], 600, self::MAX_PHAR_SIZE);
		if(strlen($data) < $this->minPharSize){
			throw new UpdateException("Downloaded file is too small (" . strlen($data) . " bytes); the download was probably cut off");
		}
		if(!hash_equals($release->pharSha256, hash("sha256", $data))){
			throw new UpdateException("Downloaded file does not match the SHA-256 digest published with release " . $release->tag);
		}

		$temp = self::tempPathFor($destination);
		try{
			self::writeFully($temp, $data);
			self::verifyPhar($temp, $release->tag);
			if(!@rename($temp, $destination)){
				throw new UpdateException("Could not move the verified download to $destination (check folder permissions)");
			}
		}finally{
			if(is_file($temp)){
				@unlink($temp);
			}
		}
	}

	/**
	 * @throws UpdateException
	 */
	public static function verifyPhar(string $path, string $expectedRelease) : void{
		try{
			$phar = new \Phar($path);
			$metadata = $phar->getMetadata(["allowed_classes" => false]);
			unset($phar);
		}catch(\Exception $e){
			throw new UpdateException("Downloaded file is not a valid phar: " . $e->getMessage(), 0, $e);
		}
		$release = is_array($metadata) ? ($metadata["fenix_release"] ?? null) : null;
		if($release !== $expectedRelease){
			throw new UpdateException("Downloaded phar reports release " . (is_string($release) ? $release : "(none)") . ", expected $expectedRelease");
		}
		if(!is_array($metadata) || ($metadata["fenix_development_build"] ?? true) !== false){
			throw new UpdateException("Downloaded phar is a development build");
		}
	}

	/**
	 * A unique file name next to $destination, ending in .phar so that it can be opened as a phar.
	 */
	public static function tempPathFor(string $destination) : string{
		return dirname($destination) . DIRECTORY_SEPARATOR . "." . basename($destination) . "." . bin2hex(random_bytes(6)) . ".download.phar";
	}

	/**
	 * @throws UpdateException
	 */
	private static function writeFully(string $path, string $data) : void{
		$handle = @fopen($path, "xb");
		if($handle === false){
			throw new UpdateException("Could not create $path (check folder permissions)");
		}
		try{
			if(fwrite($handle, $data) !== strlen($data) || !fflush($handle)){
				throw new UpdateException("Could not write the download to $path (disk full?)");
			}
		}finally{
			fclose($handle);
		}
	}
}
