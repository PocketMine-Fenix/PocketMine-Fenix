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

/**
 * Prints PacketHashes::make() as JSON, made with the classes of nethergamesmc/bedrock-protocol instead of our copies.
 *
 * To compare every packet, not only those with a copy (about half a minute), run this file twice and compare the output:
 *   php packet-hashes.php --every-packet
 *   php packet-hashes.php --every-packet --copies
 */

namespace pocketmine\fenix\compat;

use Composer\Autoload\ClassLoader;
use pocketmine\utils\Utils;
use function dirname;
use function file_exists;
use function fwrite;
use function in_array;
use function json_encode;
use function realpath;
use function str_replace;
use function strlen;
use function substr;
use const JSON_THROW_ON_ERROR;
use const STDERR;

$root = dirname(__DIR__, 4);
require $root . "/vendor/autoload.php";

$everyPacket = in_array("--every-packet", $argv ?? [], true);
if(in_array("--copies", $argv ?? [], true)){
	echo json_encode(PacketHashes::make($everyPacket), JSON_THROW_ON_ERROR);
	exit(0);
}

$library = [];
foreach(Utils::stringifyKeys(ProtocolCopies::getAll($root)) as $class => $copy){
	$path = $root . "/vendor/nethergamesmc/bedrock-protocol/src/" . str_replace("\\", "/", substr($class, strlen("pocketmine\\network\\mcpe\\protocol\\"))) . ".php";
	if(!file_exists($path)){
		fwrite(STDERR, "$path does not exist");
		exit(1);
	}
	$library[$class] = $path;
}
foreach(ClassLoader::getRegisteredLoaders() as $loader){
	$loader->addClassMap($library);
}

$hashes = PacketHashes::make($everyPacket);
foreach(Utils::stringifyKeys($library) as $class => $path){
	/** @phpstan-var class-string $class */
	if(realpath((string) (new \ReflectionClass($class))->getFileName()) !== realpath($path)){
		fwrite(STDERR, "$class was not loaded from the library");
		exit(1);
	}
}
echo json_encode($hashes, JSON_THROW_ON_ERROR);
