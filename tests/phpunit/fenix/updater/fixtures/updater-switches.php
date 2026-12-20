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

/*
 * Used by UpdaterSwitchesTest: reads the auto-updater switches the way GitHubUpdateChecker does, with this process's
 * command-line options. Usage: php updater-switches.php [--options...] <vendor/autoload.php> <directory with pocketmine.yml>
 * Prints JSON. Sends nothing anywhere.
 */

namespace pocketmine\fenix\updater;

use pocketmine\ServerConfigGroup;
use pocketmine\utils\Config;
use Symfony\Component\Filesystem\Path;
use function count;
use function fwrite;
use function is_array;
use function is_string;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use const STDERR;

$argv = $_SERVER["argv"] ?? [];
$dir = is_array($argv) && count($argv) >= 3 ? $argv[count($argv) - 1] : null;
$autoload = is_array($argv) && count($argv) >= 3 ? $argv[count($argv) - 2] : null;
if(!is_string($dir) || !is_string($autoload)){
	fwrite(STDERR, "usage: updater-switches.php [--options...] <autoload.php> <directory>\n");
	exit(1);
}
require $autoload;

$group = new ServerConfigGroup(
	new Config(Path::join($dir, "pocketmine.yml"), Config::YAML),
	new Config(Path::join($dir, "server.properties"), Config::PROPERTIES, [])
);
echo json_encode([
	//the readers the server itself uses (checksEnabled(), onReleaseFetched(), PlayerSessionTracker)
	"enabled" => GitHubUpdateChecker::checksEnabledIn($group),
	"autoDownload" => GitHubUpdateChecker::autoDownloadEnabled($group),
	"notifyOpsOnJoin" => GitHubUpdateChecker::notifyOpsOnJoin($group),
], JSON_THROW_ON_ERROR);
