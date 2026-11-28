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

namespace pocketmine\fenix\performance;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function is_file;
use function preg_match;
use function preg_quote;
use function preg_split;
use function random_bytes;
use function rename;
use function rtrim;
use function str_contains;
use function strtolower;
use function trim;
use function unlink;

/**
 * Reads and changes the `performance-profile` line of server.properties directly on disk.
 *
 * The server's in-memory copy of server.properties is NOT used and NOT saved: saving it would rewrite the whole file
 * from memory and drop changes the owner made while the server runs (for example in a host panel's file editor) and
 * every comment. Here the file is re-read, only that one line is replaced, added or removed, and the result is
 * written to a temporary file that then replaces the original.
 */
final class ProfileSelectionFile{

	private function __construct(){
		//NOOP
	}

	/** The selected profile as written in the file, lower-cased; null when there is no selection. */
	public static function read(string $propertiesFile) : ?string{
		$value = ProfileOverlay::readPropertiesFile($propertiesFile)[ProfileOverlay::SELECTION_KEY] ?? null;
		$name = $value === null ? "" : strtolower(trim((string) $value));
		return in_array($name, ProfileOverlay::NONE, true) ? null : $name;
	}

	/**
	 * Sets (or with null removes) the selection. Every other line of the file is kept byte for byte.
	 *
	 * @throws \RuntimeException if the file cannot be written
	 */
	public static function write(string $propertiesFile, ?string $name) : void{
		$content = is_file($propertiesFile) ? @file_get_contents($propertiesFile) : "";
		if($content === false){
			throw new \RuntimeException("Cannot read $propertiesFile");
		}
		$newline = str_contains($content, "\r\n") ? "\r\n" : "\n";
		$split = $content === "" ? [] : preg_split('/\r?\n/', rtrim($content, "\r\n"));
		$lines = $split === false ? [] : $split;
		$pattern = '/^\s*' . preg_quote(ProfileOverlay::SELECTION_KEY, '/') . '\s*=/';
		$result = [];
		$replaced = false;
		foreach($lines as $line){
			if(preg_match($pattern, $line) === 1){
				if($name !== null && !$replaced){
					$result[] = ProfileOverlay::SELECTION_KEY . "=" . $name;
				}
				$replaced = true;
				continue;
			}
			$result[] = $line;
		}
		if(!$replaced && $name !== null){
			$result[] = ProfileOverlay::SELECTION_KEY . "=" . $name;
		}
		$temporary = dirname($propertiesFile) . "/.server.properties." . bin2hex(random_bytes(4)) . ".tmp";
		if(@file_put_contents($temporary, implode($newline, $result) . $newline) === false){
			throw new \RuntimeException("Cannot write $temporary");
		}
		if(!@rename($temporary, $propertiesFile)){
			@unlink($temporary);
			throw new \RuntimeException("Cannot replace $propertiesFile");
		}
	}
}
