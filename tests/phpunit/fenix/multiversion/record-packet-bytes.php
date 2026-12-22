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
 * Records the bytes every protocol gets for every packet fixture in packet-bytes.hashes. Run it to accept a change
 * reported by PacketBytesTest, and after adding a Minecraft version so that it is covered too:
 *
 *   php tests/phpunit/fenix/multiversion/record-packet-bytes.php
 */

namespace pocketmine\fenix\multiversion;

use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\fenix\multiversion\fixture\PacketBytes;
use pocketmine\fenix\multiversion\fixture\RoundTripRunner;
use function count;
use function dirname;
use function file_put_contents;
use function printf;

require_once dirname(__DIR__, 4) . "/vendor/autoload.php";

$protocols = KnownProtocols::all();
$packets = [];
foreach(RoundTripRunner::poolPackets() as $class){
	$packets[RoundTripRunner::shortName($class)] = PacketBytes::encode($class, $protocols);
}
file_put_contents(PacketBytes::FILE, PacketBytes::format($packets, $protocols));
printf("Recorded %d packets for %d protocols. Check the diff of packet-bytes.hashes before committing it.\n", count($packets), count($protocols));
