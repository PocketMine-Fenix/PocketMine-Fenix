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

use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fread;
use function fwrite;
use function hash_final;
use function hash_init;
use function hash_update;
use function is_file;
use function sha1;
use function strlen;
use const DIRECTORY_SEPARATOR;

/**
 * A release server for the updater task tests: responses are files in a directory (named by the SHA-1 of the URL),
 * so that a task on a worker thread, which cannot share objects with the test, finds them. URLs are still checked
 * with CurlReleaseHttp::checkUrl().
 */
final class DirectoryReleaseHttp implements ReleaseHttp{

	public function __construct(
		private string $userAgent,
		private string $directory
	){}

	public static function serve(string $directory, string $url, string $body) : void{
		file_put_contents($directory . DIRECTORY_SEPARATOR . sha1($url), $body);
	}

	private function pathFor(string $url) : string{
		CurlReleaseHttp::checkUrl($url);
		$path = $this->directory . DIRECTORY_SEPARATOR . sha1($url);
		if(!is_file($path)){
			throw new UpdateException("HTTP 404 from the test release server (requested by " . $this->userAgent . ")");
		}
		return $path;
	}

	public function get(string $url, array $headers, int $timeoutSeconds, int $maxBytes) : string{
		$body = (string) file_get_contents($this->pathFor($url));
		if(strlen($body) > $maxBytes){
			throw new UpdateException("Download is larger than $maxBytes bytes");
		}
		return $body;
	}

	public function download(string $url, $handle, int $timeoutSeconds, int $maxBytes) : string{
		$in = fopen($this->pathFor($url), "rb");
		if($in === false){
			throw new UpdateException("test release server cannot read its file");
		}
		$hash = hash_init("sha256");
		$received = 0;
		try{
			while(($chunk = fread($in, 8192)) !== false && $chunk !== ""){
				$received += strlen($chunk);
				if($received > $maxBytes){
					throw new UpdateException("Download is larger than $maxBytes bytes");
				}
				if(fwrite($handle, $chunk) !== strlen($chunk)){
					throw new UpdateException("Could not write the download to disk (disk full?)");
				}
				hash_update($hash, $chunk);
			}
		}finally{
			fclose($in);
		}
		return hash_final($hash);
	}
}
