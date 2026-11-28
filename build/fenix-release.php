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

/**
 * PocketMine-Fenix: prepares a checkout for a release build (used by .github/workflows/fenix-release.yml).
 *
 *   php build/fenix-release.php check <tag>     validates the tag against FenixVersion::RELEASE and the changelog
 *   php build/fenix-release.php prepare <tag>   does the checks, then marks the checkout as a release (non-development) build
 *   php build/fenix-release.php changelog <tag> prints the changelog path for the tag
 */

namespace pocketmine\build\fenix_release;

use pocketmine\fenix\FenixVersion;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function in_array;
use function is_file;
use function preg_match;
use function preg_replace;
use function str_replace;
use const PHP_EOL;
use const STDERR;

require dirname(__DIR__) . '/vendor/autoload.php';

function fail(string $message) : never{
	fwrite(STDERR, "fenix-release: $message" . PHP_EOL);
	exit(1);
}

function changelogPath(string $tag) : string{
	[$major, $minor] = explode(".", $tag, 3);
	return "changelogs/fenix/$major.$minor.md";
}

function check(string $root, string $tag) : void{
	if(preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $tag) !== 1){
		fail("tag \"$tag\" is not X.Y.Z");
	}
	if(FenixVersion::RELEASE !== $tag){
		fail("tag $tag does not match FenixVersion::RELEASE (" . FenixVersion::RELEASE . "); bump src/fenix/FenixVersion.php first");
	}
	$changelog = changelogPath($tag);
	$contents = is_file("$root/$changelog") ? file_get_contents("$root/$changelog") : false;
	if($contents === false){
		fail("$changelog does not exist");
	}
	$lines = explode("\n", str_replace("\r\n", "\n", $contents), 100_000);
	if(!in_array("# $tag", $lines, true) && !in_array("## $tag", $lines, true)){
		fail("$changelog has no \"# $tag\" or \"## $tag\" heading");
	}
}

/**
 * Sets IS_DEVELOPMENT_BUILD to false in the given file, which must contain exactly one such constant.
 */
function markRelease(string $path) : void{
	$contents = file_get_contents($path);
	if($contents === false){
		fail("cannot read $path");
	}
	$count = 0;
	$updated = preg_replace('/(public const IS_DEVELOPMENT_BUILD = )(true|false);/', '${1}false;', $contents, -1, $count);
	if($updated === null || $count !== 1){
		fail("expected exactly one IS_DEVELOPMENT_BUILD constant in $path");
	}
	file_put_contents($path, $updated);
}

$root = dirname(__DIR__);
if(count($argv) !== 3){
	fail("usage: php build/fenix-release.php check|prepare|changelog <tag>");
}
[, $command, $tag] = $argv;
switch($command){
	case "check":
		check($root, $tag);
		echo "Release $tag is consistent" . PHP_EOL;
		break;
	case "prepare":
		check($root, $tag);
		markRelease("$root/src/fenix/FenixVersion.php");
		markRelease("$root/src/VersionInfo.php"); //otherwise the server refuses to start without settings.enable-dev-builds
		echo "Prepared release build of " . FenixVersion::RELEASE . PHP_EOL;
		break;
	case "changelog":
		check($root, $tag);
		echo changelogPath($tag) . PHP_EOL;
		break;
	default:
		fail("unknown command $command");
}
