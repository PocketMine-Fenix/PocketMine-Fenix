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
use function clearstatcache;
use function dirname;
use function fclose;
use function fflush;
use function filesize;
use function fopen;
use function fread;
use function fseek;
use function fsync;
use function hash_equals;
use function is_array;
use function is_file;
use function is_string;
use function random_bytes;
use function rename;
use function strlen;
use function strpos;
use function unlink;
use function unpack;
use function unserialize;
use const DIRECTORY_SEPARATOR;
use const SEEK_CUR;

/**
 * PocketMine-Fenix: downloads a release phar and only keeps it if it is authentic and complete.
 *
 * Authenticity rests entirely on GitHub: the file comes over verified TLS from GitHub's release hosts and must match
 * the SHA-256 digest that the GitHub Releases API publishes for the asset. After that the file must open as a phar
 * (which also checks the phar's built-in SHA-1 checksum, an integrity check that a forger could recompute) and its
 * embedded Fenix release number must equal the release tag and not be a development build.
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

		$temp = self::tempPathFor($destination);
		try{
			$handle = @fopen($temp, "xb");
			if($handle === false){
				throw new UpdateException("Could not create $temp (check folder permissions)");
			}
			try{
				$sha256 = $this->http->download($release->pharUrl, $handle, 600, self::MAX_PHAR_SIZE);
				self::flushToDisk($handle, $temp);
			}finally{
				$closed = fclose($handle);
			}
			if(!$closed){
				throw new UpdateException("Could not finish writing $temp (disk full?)");
			}

			clearstatcache(true, $temp);
			$size = filesize($temp);
			if($size === false || $size < $this->minPharSize){
				throw new UpdateException("Downloaded file is too small (" . ($size === false ? "?" : $size) . " bytes); the download was probably cut off");
			}
			if(!hash_equals($release->pharSha256, $sha256)){
				throw new UpdateException("Downloaded file does not match the SHA-256 digest published with release " . $release->tag);
			}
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
	 * @param resource $handle
	 * @throws UpdateException
	 */
	public static function flushToDisk($handle, string $path) : void{
		if(!fflush($handle) || !fsync($handle)){
			throw new UpdateException("Could not flush $path to disk");
		}
	}

	/**
	 * Returns the Fenix release number embedded in a phar, or null if the file is not a PocketMine-Fenix release phar.
	 * Reads the file itself (see readMetadata()), so it is always current.
	 */
	public static function readRelease(string $path) : ?string{
		$release = self::readMetadata($path)["fenix_release"] ?? null;
		return is_string($release) ? $release : null;
	}

	/**
	 * Reads the global metadata of a phar straight from the file.
	 *
	 * The phar extension keeps every archive it opened cached by path for the rest of the process, so new \Phar() on a
	 * path whose file was replaced (the installed phar after /updatepm, a re-downloaded PocketMine-Fenix.phar.new)
	 * returns the old contents. This reader has no cache.
	 *
	 * @return mixed[]|null null if the file is not a readable phar
	 */
	public static function readMetadata(string $path) : ?array{
		$handle = @fopen($path, "rb");
		if($handle === false){
			return null;
		}
		try{
			$head = fread($handle, 1024 * 1024); //the stub
			if($head === false || ($token = strpos($head, "__HALT_COMPILER();")) === false){
				return null;
			}
			//same rules as ext-phar: the manifest follows the token, optionally after a closing tag and a newline
			$offset = $token + 18;
			if(($head[$offset] ?? "") === " " || ($head[$offset] ?? "") === "\n"){
				if(($head[$offset + 1] ?? "") === "?" && ($head[$offset + 2] ?? "") === ">"){
					$offset += 3;
					if(($head[$offset] ?? "") === "\r"){
						$offset++;
					}
					if(($head[$offset] ?? "") === "\n"){
						$offset++;
					}
				}
			}
			if(fseek($handle, $offset) !== 0){
				return null;
			}
			//manifest length, file count, API version, flags, alias length
			$fixed = fread($handle, 18);
			if($fixed === false || strlen($fixed) !== 18){
				return null;
			}
			$aliasLength = unpack("V", $fixed, 14);
			if($aliasLength === false || $aliasLength[1] > 65535 || ($aliasLength[1] > 0 && fseek($handle, $aliasLength[1], SEEK_CUR) !== 0)){
				return null;
			}
			$lengthBytes = fread($handle, 4);
			$metadataLength = $lengthBytes !== false && strlen($lengthBytes) === 4 ? unpack("V", $lengthBytes) : false;
			if($metadataLength === false || $metadataLength[1] > 1024 * 1024){
				return null;
			}
			if($metadataLength[1] === 0){
				return [];
			}
			$serialized = fread($handle, $metadataLength[1]);
			if($serialized === false || strlen($serialized) !== $metadataLength[1]){
				return null;
			}
			$metadata = @unserialize($serialized, ["allowed_classes" => false]);
			return is_array($metadata) ? $metadata : null;
		}finally{
			fclose($handle);
		}
	}

	/**
	 * Checks a freshly downloaded file. $path must be a path this process has never opened as a phar before (the
	 * unique temporary download name), see readMetadata().
	 *
	 * @throws UpdateException
	 */
	public static function verifyPhar(string $path, string $expectedRelease) : void{
		try{
			//opening checks the manifest and the phar's SHA-1 checksum (integrity, not authenticity)
			new \Phar($path);
		}catch(\Exception $e){
			throw new UpdateException("Downloaded file is not a valid phar: " . $e->getMessage(), 0, $e);
		}
		self::checkMetadata(self::readMetadata($path), $expectedRelease);
	}

	/**
	 * @param mixed[]|null $metadata
	 * @throws UpdateException
	 */
	public static function checkMetadata(?array $metadata, string $expectedRelease) : void{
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
}
