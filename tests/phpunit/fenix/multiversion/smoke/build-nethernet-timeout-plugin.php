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
 * Builds the test-only FenixNetherNetTimeout.phar (TESTING.md, section 7) into the current folder.
 *
 * Usage: php -d phar.readonly=0 tests/phpunit/fenix/multiversion/smoke/build-nethernet-timeout-plugin.php
 */

namespace pocketmine\fenix\smoke\build_nethernet_timeout_plugin;

use function file_exists;
use function getcwd;
use function ini_get;
use function unlink;
use const DIRECTORY_SEPARATOR;
use const PHP_EOL;

if(ini_get("phar.readonly") === "1"){
	echo "Run with: php -d phar.readonly=0 " . __FILE__ . PHP_EOL;
	exit(1);
}
$target = getcwd() . DIRECTORY_SEPARATOR . "FenixNetherNetTimeout.phar";
if(file_exists($target)){
	unlink($target);
}
$phar = new \Phar($target);
$phar->buildFromDirectory(__DIR__ . DIRECTORY_SEPARATOR . "nethernet-timeout-plugin");
$phar->setStub("<?php __HALT_COMPILER();");
echo "Wrote $target; copy it into the server's plugins folder (test only)." . PHP_EOL;
