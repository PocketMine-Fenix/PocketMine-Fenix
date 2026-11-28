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
 * Boot smoke test: start the server from source with a clean data directory, wait until it is ready,
 * check that tools/ping-server.php gets a reply advertising the expected protocol and game version,
 * stop the server cleanly, and fail on any ERROR / CRITICAL / EMERGENCY / ALERT line in the log.
 *
 * Usage (from the repository root):
 *   php tests/phpunit/multiversion/smoke/boot-smoke-test.php [--port=19190] [--timeout=180] [--keep-data]
 *
 * Exit code 0 on success, 1 on failure. Works on Linux, macOS and Windows.
 */

namespace pocketmine\multiversion\smoke;

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use function array_slice;
use function count;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function fwrite;
use function getopt;
use function implode;
use function is_dir;
use function microtime;
use function mkdir;
use function mt_rand;
use function preg_match;
use function preg_match_all;
use function printf;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function sys_get_temp_dir;
use function usleep;
use const PHP_BINARY;
use const PHP_EOL;
use const PHP_INT_MAX;

$root = dirname(__DIR__, 4);
require_once $root . "/vendor/autoload.php";

$options = getopt("", ["port:", "timeout:", "keep-data"]);
$port = isset($options["port"]) ? (int) $options["port"] : mt_rand(20000, 40000);
$timeout = isset($options["timeout"]) ? (int) $options["timeout"] : 180;
$keepData = isset($options["keep-data"]);

$started = microtime(true);
$dataDir = Path::join(sys_get_temp_dir(), "fenix-boot-smoke-" . mt_rand());
$pluginsDir = Path::join($dataDir, "plugins");
mkdir($pluginsDir, 0777, true);
$serverStdout = Path::join($dataDir, "stdout.log");
$serverLog = Path::join($dataDir, "server.log");

function info(string $message) : void{
	echo "[boot-smoke] $message" . PHP_EOL;
}

function fail(string $message) : never{
	global $dataDir;
	info("FAIL: $message");
	info("data directory kept for inspection: $dataDir");
	exit(1);
}

/**
 * Polls a file until $pattern matches, the timeout expires or $alive() returns false.
 *
 * @phpstan-param \Closure() : bool $alive
 */
function waitForPattern(string $file, string $pattern, float $timeoutSeconds, \Closure $alive) : ?string{
	$deadline = microtime(true) + $timeoutSeconds;
	while(microtime(true) < $deadline){
		if(file_exists($file)){
			$contents = (string) file_get_contents($file);
			if(preg_match($pattern, $contents, $m) === 1){
				return $m[1] ?? $m[0];
			}
		}
		if(!$alive()){
			return null;
		}
		usleep(200_000);
	}
	return null;
}

$serverCommand = [
	PHP_BINARY,
	Path::join($root, "src", "PocketMine.php"),
	"--no-wizard",
	"--disable-ansi",
	"--disable-readline",
	"--data=$dataDir",
	"--plugins=$pluginsDir",
	"--server-port=$port",
	"--enable-ipv6=off",
	"--anonymous-statistics.enabled=0",
	"--auto-report.enabled=0",
	"--auto-updater.enabled=0",
	"--settings.enable-dev-builds=1",
	"--debug.level=1",
];
info("starting server from source on UDP port $port (data: $dataDir)");
$server = proc_open($serverCommand, [
	0 => ["pipe", "r"],
	1 => ["file", $serverStdout, "w"],
	2 => ["file", $serverStdout, "a"],
], $serverPipes, $root);
if($server === false){
	fail("could not start the server process");
}
//before PHP 8.3, proc_get_status() reports the real exit code only on the first call after the process ended
$serverExitCode = null;
$serverAlive = function() use ($server, &$serverExitCode) : bool{
	if($serverExitCode !== null){
		return false;
	}
	$status = proc_get_status($server);
	if(!$status["running"]){
		$serverExitCode = $status["exitcode"];
		return false;
	}
	return true;
};

$ready = waitForPattern($serverStdout, '/Done \(([0-9.]+)s\)!/', $timeout, $serverAlive);
if($ready === null){
	$tail = implode(PHP_EOL, array_slice(explode("\n", (string) @file_get_contents($serverStdout), PHP_INT_MAX), -40));
	proc_terminate($server);
	fail("server did not report ready within {$timeout}s" . ($serverAlive() ? "" : " (process exited)") . PHP_EOL . $tail);
}
info("server ready (startup took {$ready}s)");

//ping it like a client would, with the stock tool
$pingStdout = Path::join($dataDir, "ping.log");
$ping = proc_open([PHP_BINARY, Path::join("tools", "ping-server.php"), "127.0.0.1", (string) $port], [
	0 => ["pipe", "r"],
	1 => ["file", $pingStdout, "w"],
	2 => ["file", $pingStdout, "a"],
], $pingPipes, $root);
if($ping === false){
	fail("could not start tools/ping-server.php");
}
$payload = waitForPattern($pingStdout, '/Payload: (MCPE;[^\r\n]*)/', 30, fn() => proc_get_status($ping)["running"]);
proc_terminate($ping);
foreach($pingPipes as $pipe){
	fclose($pipe);
}
proc_close($ping);
if($payload === null){
	fail("no ping reply from the server within 30s" . PHP_EOL . (string) @file_get_contents($pingStdout));
}
info("ping reply: $payload");

//MCPE;<motd>;<protocol>;<version>;<online>;<max>;<server id>;<sub motd>;<gamemode>;...
$fields = explode(";", $payload, 32);
$failures = [];
if(count($fields) < 4){
	$failures[] = "malformed ping payload";
}else{
	if((int) $fields[2] !== ProtocolInfo::CURRENT_PROTOCOL){
		$failures[] = "server advertises protocol {$fields[2]}, expected " . ProtocolInfo::CURRENT_PROTOCOL;
	}
	if($fields[3] !== ProtocolInfo::MINECRAFT_VERSION_NETWORK){
		$failures[] = "server advertises version {$fields[3]}, expected " . ProtocolInfo::MINECRAFT_VERSION_NETWORK;
	}
}

info("stopping server");
fwrite($serverPipes[0], "stop" . PHP_EOL);
fclose($serverPipes[0]);
$deadline = microtime(true) + 60;
while($serverAlive() && microtime(true) < $deadline){
	usleep(200_000);
}
if($serverAlive()){
	proc_terminate($server);
	$failures[] = "server did not stop within 60s of the stop command";
	$exitCode = -1;
}else{
	$exitCode = $serverExitCode;
	proc_close($server);
	if($exitCode !== 0){
		$failures[] = "server exited with code $exitCode";
	}
}

$log = (string) @file_get_contents(file_exists($serverLog) ? $serverLog : $serverStdout);
if(preg_match_all('/^.*\/(ERROR|CRITICAL|EMERGENCY|ALERT)\]:.*$/m', $log, $matches) > 0){
	$failures[] = count($matches[0]) . " error line(s) in the server log:" . PHP_EOL . implode(PHP_EOL, array_slice($matches[0], 0, 30));
}
if(preg_match('/Graceful shutdown|Stopping the server|Stopping other threads/i', $log) !== 1){
	$failures[] = "no shutdown message in the server log";
}

if(count($failures) > 0){
	fail(implode(PHP_EOL, $failures));
}

if(!$keepData && is_dir($dataDir)){
	(new Filesystem())->remove($dataDir);
}
printf("[boot-smoke] PASS: booted, answered ping with protocol %d / %s, stopped cleanly (%.1fs total)" . PHP_EOL,
	ProtocolInfo::CURRENT_PROTOCOL, ProtocolInfo::MINECRAFT_VERSION_NETWORK, microtime(true) - $started);
exit(0);
