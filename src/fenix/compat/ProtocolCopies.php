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

namespace pocketmine\fenix\compat;

use Composer\Autoload\ClassLoader;
use pocketmine\utils\Utils;
use function count;
use function realpath;
use function str_replace;
use function strlen;
use function substr;

/**
 * The adjusted copies of BedrockProtocol classes in generated/network/mcpe/protocol, which are written by
 * build/codegen/fenix-protocol-copies.php and must be loaded instead of the library's own classes.
 */
final class ProtocolCopies{
	private const NAMESPACE = "pocketmine\\network\\mcpe\\protocol\\";

	private function __construct(){
		//NOOP
	}

	/**
	 * @return string[] class name => path of the copy
	 * @phpstan-return array<string, string>
	 */
	public static function getAll(string $root) : array{
		$folder = $root . "/generated/network/mcpe/protocol";
		$copies = [];
		/** @var string $path */
		foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME)) as $path){
			$copies[self::NAMESPACE . str_replace(["/", "\\"], "\\", substr($path, strlen($folder) + 1, -strlen(".php")))] = $path;
		}
		return $copies;
	}

	/**
	 * Used by build/server-phar.php. The phar gets the same Composer autoloader as the folder it is built from.
	 *
	 * @throws \RuntimeException if plugins would get one of the library's own classes
	 */
	public static function checkAutoloader(string $root) : void{
		$copies = self::getAll($root);
		if(count($copies) === 0){
			throw new \RuntimeException("The adjusted packet classes are missing: run composer update-codegen");
		}
		foreach(Utils::stringifyKeys($copies) as $class => $path){
			$found = false;
			foreach(ClassLoader::getRegisteredLoaders() as $loader){
				if(($found = $loader->findFile($class)) !== false){
					break;
				}
			}
			if($found === false || realpath($found) !== realpath($path)){
				throw new \RuntimeException("$class would be loaded from " . ($found === false ? "nowhere" : $found) . " instead of $path: check \"classmap\" in composer.json and run composer install");
			}
		}
	}
}
