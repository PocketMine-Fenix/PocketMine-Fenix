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
 * PocketMine-Fenix: regenerates the release phars used by the updater tests.
 * Run with: php -d phar.readonly=0 tests/phpunit/fenix/updater/fixtures/make-fixtures.php [--force]
 * Existing fixtures are kept unless --force is given, so that adding one does not rewrite the others.
 */

namespace pocketmine\fenix\updater\fixtures;

use function file_exists;
use function in_array;
use function str_starts_with;
use function unlink;

$force = in_array("--force", $argv ?? [], true);

//a release that cannot run on this PHP: it unpacks itself, prints why and exits with an error
$broken = "<?php echo 'Cache ready at example', PHP_EOL, 'Unable to find the Example (example) extension.', PHP_EOL; exit(1); __HALT_COMPILER();";

foreach([
	"release-5.49.0.phar" => ["fenix_release" => "5.49.0", "fenix_development_build" => false],
	"dev-5.49.0.phar" => ["fenix_release" => "5.49.0", "fenix_development_build" => true],
	"release-5.49.1.phar" => ["fenix_release" => "5.49.1", "fenix_development_build" => false],
	"release-5.49.2.phar" => ["fenix_release" => "5.49.2", "fenix_development_build" => false],
	"broken-5.49.1.phar" => ["fenix_release" => "5.49.1", "fenix_development_build" => false],
	//a world format number no real release reaches
	"newworld-5.49.1.phar" => ["fenix_release" => "5.49.1", "fenix_development_build" => false, "fenix_world_version" => 1_000_000],
] as $name => $metadata){
	$path = __DIR__ . "/" . $name;
	if(file_exists($path)){
		if(!$force){
			continue;
		}
		unlink($path);
	}
	$phar = new \Phar($path);
	$phar->addFromString("src/PocketMine.php", "<?php echo 'fixture';\n");
	$phar->setMetadata($metadata);
	$phar->setStub(str_starts_with($name, "broken") ? $broken : "<?php __HALT_COMPILER();");
	$phar->setSignatureAlgorithm(\Phar::SHA1);
	unset($phar);
	echo "Wrote $path\n";
}
