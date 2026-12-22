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
 * Join simulation: start the server from source and let the plugin in join-simulation/ join one simulated client for
 * every protocol the server accepts. A protocol passes when its client logs in, receives chunks and the spawn status,
 * stays connected while moving, breaks and places a block, chats, runs a command, answers a form, sees another player,
 * and can decode every packet it was sent, the contents of the chunks included. The clients are attached to the server's sessions directly: no network,
 * Xbox login or encryption is involved, and this is not a substitute for a real client.
 *
 * Usage (from the repository root):
 *   php tests/phpunit/fenix/multiversion/smoke/join-simulation-test.php [--port=N] [--timeout=S] [--keep-data]
 *
 * Exit code 0 on success, 1 when a protocol fails, the server logs an error or nothing ran.
 */

namespace pocketmine\fenix\multiversion\smoke\joinsim;

use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\fenix\multiversion\smoke\SmokeServer;
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use function array_diff;
use function array_slice;
use function count;
use function dirname;
use function file_get_contents;
use function getopt;
use function implode;
use function is_array;
use function is_file;
use function json_decode;
use function microtime;
use function mt_rand;
use function printf;
use function sys_get_temp_dir;
use const PHP_EOL;

$root = dirname(__DIR__, 5);
require_once $root . "/vendor/autoload.php";
require_once __DIR__ . "/SmokeServer.php";
require_once __DIR__ . "/../fixture/KnownProtocols.php";

function info(string $message) : void{
	echo "[join-simulation] $message" . PHP_EOL;
}

$options = getopt("", ["port:", "timeout:", "keep-data"]);
$port = isset($options["port"]) ? (int) $options["port"] : mt_rand(20000, 40000);
$timeout = isset($options["timeout"]) ? (int) $options["timeout"] : 300;

$started = microtime(true);
$dataDir = Path::join(sys_get_temp_dir(), "fenix-join-simulation-" . mt_rand());
info("starting server from source on port $port (data: $dataDir)");
//only what the simulation needs differs from the defaults
$server = SmokeServer::start($root, $dataDir, __DIR__ . "/join-simulation", $port, [
	"--xbox-auth=off",
	"--network.enable-encryption=0",
	"--max-players=1000", //one player per protocol, the default is 20
	"--level-type=FLAT", //flat ground to walk and build on
	"--transport.name=raknet", //no client uses a transport; this opens no port but the server's
	"--console.enable-input=0",
]);
if($server === null){
	info("FAIL: could not start the server process");
	exit(1);
}

$failures = [];
if(!$server->waitForExit($timeout)){
	$server->kill();
	$server->waitForExit(10);
	$failures[] = "server still running after {$timeout}s, stopped it";
}
$exitCode = $server->close();
if($exitCode !== 0){
	$failures[] = "server exited with code $exitCode";
}

$errorLines = $server->errorLines(withoutNetherNet: true);
if(count($errorLines) > 0){
	$failures[] = count($errorLines) . " error line(s) in the server log:" . PHP_EOL . implode(PHP_EOL, array_slice($errorLines, 0, 30));
}

$resultFile = Path::join($dataDir, "plugin_data", "FenixJoinSimulation", "result.json");
$results = is_file($resultFile) ? json_decode((string) file_get_contents($resultFile), true) : null;
if(!is_array($results) || count($results) === 0){
	$failures[] = "nothing ran: the simulation left no result";
	$results = [];
}

$simulated = [];
$failedProtocols = 0;
foreach($results as $result){
	/** @var array{protocol: int, version: string, failures: array<string, string>} $result */
	$protocol = $result["protocol"];
	$simulated[] = $protocol;
	$problems = [];
	foreach(Utils::stringifyKeys($result["failures"]) as $failure => $details){
		$problems[] = $details === "" ? $failure : "$failure ($details)";
	}

	if(count($problems) > 0){
		$failedProtocols++;
	}
	info((count($problems) > 0 ? "FAIL " : "ok   ") . "$protocol (Minecraft {$result["version"]})" .
		(count($problems) > 0 ? ": " . implode("; ", $problems) : ""));
}

//not ACCEPTED_PROTOCOL: the plugin takes its clients from it, so a version dropped by a merge would not be noticed. A
//protocol of ProtocolInfo that is missing here was dropped, or the server switches to it at login (SWITCHED_AT_LOGIN in
//JoinSimulation.php). If it was dropped on purpose, leave it out here.
$missing = array_diff(KnownProtocols::all(), $simulated);
if(count($results) > 0 && count($missing) > 0){
	$failures[] = "protocols of ProtocolInfo that were not simulated: " . implode(", ", $missing);
}
if($failedProtocols > 0){
	$failures[] = "$failedProtocols of " . count($results) . " protocols failed";
}

if(count($failures) > 0){
	//a CI runner loses the data directory, so say what the server printed
	info("last lines of the server output:" . PHP_EOL . $server->outputTail());
	info("FAIL: " . implode(PHP_EOL, $failures));
	info("data directory kept for inspection: $dataDir");
	exit(1);
}
if(!isset($options["keep-data"])){
	(new Filesystem())->remove($dataDir);
}
printf("[join-simulation] PASS: %d protocols joined and played (%.1fs total)" . PHP_EOL, count($results), microtime(true) - $started);
exit(0);
