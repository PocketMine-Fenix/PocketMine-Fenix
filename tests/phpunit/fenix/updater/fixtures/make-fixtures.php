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
 * PocketMine-Fenix: regenerates the release phars used by the updater tests.
 * Run with: php -d phar.readonly=0 tests/phpunit/fenix/updater/fixtures/make-fixtures.php
 */

namespace pocketmine\fenix\updater\fixtures;

use function file_exists;
use function unlink;

foreach([
	"release-5.49.0.phar" => ["fenix_release" => "5.49.0", "fenix_development_build" => false],
	"dev-5.49.0.phar" => ["fenix_release" => "5.49.0", "fenix_development_build" => true],
] as $name => $metadata){
	$path = __DIR__ . "/" . $name;
	if(file_exists($path)){
		unlink($path);
	}
	$phar = new \Phar($path);
	$phar->addFromString("src/PocketMine.php", "<?php echo 'fixture';\n");
	$phar->setMetadata($metadata);
	$phar->setStub("<?php __HALT_COMPILER();");
	$phar->setSignatureAlgorithm(\Phar::SHA1);
	unset($phar);
	echo "Wrote $path\n";
}
