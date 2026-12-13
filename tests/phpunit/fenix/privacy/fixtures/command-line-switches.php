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
 * Used by ExternalReportsTest: reads the two switches the way Server does, with this process's command-line options.
 * Usage: php command-line-switches.php [--options...] <vendor/autoload.php> <directory with pocketmine.yml>
 * Prints JSON. Sends nothing anywhere.
 */

namespace pocketmine\fenix\privacy;

use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Config;
use pocketmine\YmlServerProperties as Yml;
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
	fwrite(STDERR, "usage: command-line-switches.php [--options...] <autoload.php> <directory>\n");
	exit(1);
}
require $autoload;

$group = new ServerConfigGroup(
	new Config(Path::join($dir, "pocketmine.yml"), Config::YAML),
	new Config(Path::join($dir, "server.properties"), Config::PROPERTIES, [])
);
$statistics = $group->getPropertyBool(Yml::ANONYMOUS_STATISTICS_ENABLED, false);
$autoReport = $group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, false);
$guard = ExternalReports::getActive();
echo json_encode([
	"statistics" => $statistics,
	"autoReport" => $autoReport,
	"active" => $guard !== null,
	"notice" => $guard?->getNotice(new FenixLanguage("eng")),
], JSON_THROW_ON_ERROR);
