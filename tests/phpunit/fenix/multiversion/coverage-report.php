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
 * Prints the packet x protocol coverage of the multiversion round-trip test as a Markdown table.
 *
 * Usage (from the repository root): php tests/phpunit/fenix/multiversion/coverage-report.php
 */

namespace pocketmine\fenix\multiversion;

use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\fenix\multiversion\fixture\RoundTripRunner;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Utils;
use function array_keys;
use function count;
use function dirname;
use function implode;
use function microtime;
use function printf;
use function sort;
use const PHP_EOL;

require_once dirname(__DIR__, 4) . "/vendor/autoload.php";

$start = microtime(true);
$protocols = KnownProtocols::all();
$skipped = PacketRoundTripTest::skippedPackets();

$pairs = ["covered" => 0, "known-bug" => 0, "skipped" => 0, "failing" => 0];
$cases = ["passed" => 0, "not-applicable" => 0, "known-bug" => 0, "failing" => 0];
$partial = [];
$failing = [];
$packets = RoundTripRunner::poolPackets();
foreach($packets as $class){
	$name = RoundTripRunner::shortName($class);
	if(isset($skipped[$name])){
		$pairs["skipped"] += count($protocols);
		continue;
	}
	foreach($protocols as $protocolId){
		$state = "covered";
		foreach(Utils::stringifyKeys(RoundTripRunner::casesFor($class)) as $caseLabel => $modeName){
			$failure = RoundTripRunner::run($class, $protocolId, $caseLabel);
			if($failure === null){
				$cases["passed"]++;
			}elseif(RoundTripRunner::isNotApplicable($failure)){
				$cases["not-applicable"]++;
			}elseif(KnownPacketBugs::find($name, $modeName, $protocolId) !== null){
				$cases["known-bug"]++;
				$state = $state === "failing" ? "failing" : "known-bug";
				$partial[$name][$protocolId] = true;
			}else{
				$cases["failing"]++;
				$state = "failing";
				$failing[$name][$protocolId] = true;
			}
		}
		$pairs[$state]++;
	}
}

$totalPairs = count($packets) * count($protocols);
printf("## Multiversion round-trip coverage" . PHP_EOL . PHP_EOL);
$internal = KnownProtocols::internal();
printf("- Protocols: %d (%d ... %d; internal, i.e. not accepted on the wire: %s)" . PHP_EOL, count($protocols), $protocols[0], ProtocolInfo::CURRENT_PROTOCOL, count($internal) > 0 ? implode(", ", $internal) : "none");
printf("- Packets in pool: %d, skip list: %d" . PHP_EOL, count($packets), count($skipped));
printf("- Packet x protocol pairs: %d — fully covered %d, covered with known bugs %d, skipped %d, failing %d" . PHP_EOL,
	$totalPairs, $pairs["covered"], $pairs["known-bug"], $pairs["skipped"], $pairs["failing"]);
printf("- Encode/decode cases: %d — passed %d, not applicable to the protocol %d, known bugs %d, failing %d" . PHP_EOL,
	$cases["passed"] + $cases["not-applicable"] + $cases["known-bug"] + $cases["failing"], $cases["passed"], $cases["not-applicable"], $cases["known-bug"], $cases["failing"]);
printf(PHP_EOL . "| Packet with known bugs | Affected protocols |" . PHP_EOL . "|---|---|" . PHP_EOL);
foreach(Utils::stringifyKeys($partial) as $name => $affected){
	$list = [];
	foreach(Utils::promoteKeys($affected) as $protocolId => $_){
		$list[] = (string) $protocolId;
	}
	sort($list);
	printf("| %s | %s |" . PHP_EOL, $name, count($list) === count($protocols) ? "all " . count($protocols) : implode(", ", $list));
}
if(count($failing) > 0){
	printf(PHP_EOL . "Unexpected failures (not in KnownPacketBugs): %s" . PHP_EOL, implode(", ", array_keys($failing)));
}
foreach(Utils::stringifyKeys($skipped) as $name => $reason){
	printf("- skipped %s: %s" . PHP_EOL, $name, $reason);
}
printf(PHP_EOL . "Computed in %.2fs" . PHP_EOL, microtime(true) - $start);
