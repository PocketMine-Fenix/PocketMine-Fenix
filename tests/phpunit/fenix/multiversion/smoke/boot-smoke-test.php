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
 * Boot smoke test: start the server, from source or from a built phar, with a clean data directory and the default
 * transports (transport.name: nethernet,raknet), wait until it is ready, and then
 *  - RakNet: check that tools/ping-server.php gets an unconnected pong advertising the expected protocol and version;
 *  - NetherNet: if this PHP binary has ext-webrtc, check that HTTP signaling started and answers the capability probe
 *    (GET /v1/join over TCP on the server port). The WebRTC data channel itself needs a real client and is not exercised.
 * Then stop the server cleanly, and fail on any ERROR / CRITICAL / EMERGENCY / ALERT log line. Without ext-webrtc the
 * three ERROR lines of src/fenix/network/NetherNetCheck.php are expected and tolerated (unless --require-nethernet).
 *
 * Usage (from the repository root):
 *   php tests/phpunit/fenix/multiversion/smoke/boot-smoke-test.php [--port=N] [--timeout=S] [--keep-data] [--require-nethernet]
 *       [--phar=PATH] [--release-build]
 *
 * --phar starts that phar instead of the source tree (CI and the release workflow, so that the file people download is
 * the one that was started). --release-build leaves out settings.enable-dev-builds, which a release must not need.
 *
 * Exit code 0 on success, 1 on failure. Works on Linux, macOS and Windows. The last line always states which
 * transports were exercised.
 */

namespace pocketmine\fenix\multiversion\smoke;

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function dirname;
use function explode;
use function extension_loaded;
use function fclose;
use function fgets;
use function file_exists;
use function file_get_contents;
use function fwrite;
use function getopt;
use function implode;
use function is_dir;
use function is_string;
use function microtime;
use function mkdir;
use function mt_rand;
use function phpversion;
use function preg_match;
use function preg_match_all;
use function printf;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function str_contains;
use function stream_set_timeout;
use function stream_socket_client;
use function sys_get_temp_dir;
use function trim;
use function usleep;
use const PHP_BINARY;
use const PHP_EOL;
use const PHP_INT_MAX;
use const PHP_VERSION;

$root = dirname(__DIR__, 5);
require_once $root . "/vendor/autoload.php";

$options = getopt("", ["port:", "timeout:", "keep-data", "require-nethernet", "phar:", "release-build"]);
$port = isset($options["port"]) ? (int) $options["port"] : mt_rand(20000, 40000);
$timeout = isset($options["timeout"]) ? (int) $options["timeout"] : 180;
$keepData = isset($options["keep-data"]);
$requireNetherNet = isset($options["require-nethernet"]);
$releaseBuild = isset($options["release-build"]);
//the server runs in $root, so a relative path to the phar has to be resolved here
$phar = isset($options["phar"]) && is_string($options["phar"]) ? realpath($options["phar"]) : null;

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

/**
 * Sends GET /v1/join (NetherNet's capability probe) and returns the HTTP status line, or null.
 */
function probeNetherNetSignaling(int $port) : ?string{
	$socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 5);
	if($socket === false){
		info("NetherNet signaling: TCP connect to 127.0.0.1:$port failed: $errstr");
		return null;
	}
	stream_set_timeout($socket, 5);
	fwrite($socket, "GET /v1/join HTTP/1.1\r\nHost: 127.0.0.1:$port\r\nConnection: close\r\n\r\n");
	$statusLine = fgets($socket);
	fclose($socket);
	return $statusLine === false ? null : trim($statusLine);
}

$hasWebRtc = extension_loaded("webrtc");
info("PHP " . PHP_VERSION . " (" . PHP_BINARY . "), ext-webrtc: " . ($hasWebRtc ? "yes (" . phpversion("webrtc") . ")" : "no"));
if(!$hasWebRtc && $requireNetherNet){
	fail("--require-nethernet given, but this PHP binary has no ext-webrtc");
}
if($phar === false){
	fail("--phar does not name an existing file");
}

$serverCommand = [
	PHP_BINARY,
	$phar ?? Path::join($root, "src", "PocketMine.php"),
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
	"--debug.level=1",
];
if(!$releaseBuild){
	$serverCommand[] = "--settings.enable-dev-builds=1";
}
info("starting server from " . ($phar ?? "source") . " on port $port (data: $dataDir)");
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

$failures = [];
$exercised = [];

//NetherNet: signaling listener (the WebRTC data channel needs a real client)
$stdoutSoFar = (string) @file_get_contents($serverStdout);
$signalingStarted = preg_match('/Started HTTP signaling on [^\r\n]*/', $stdoutSoFar, $signalingLine) === 1;
if($hasWebRtc){
	if(!$signalingStarted){
		$failures[] = "ext-webrtc is loaded but the log has no 'Started HTTP signaling on' line";
	}else{
		info("NetherNet: " . $signalingLine[0]);
		$status = probeNetherNetSignaling($port);
		if($status === null || preg_match('/^HTTP\/1\.[01] 2\d\d\b/', $status) !== 1){
			$failures[] = "NetherNet HTTP signaling did not answer GET /v1/join with 2xx (got: " . ($status ?? "no response") . ")";
		}else{
			info("NetherNet: GET /v1/join -> $status");
			$exercised[] = "NetherNet (HTTP signaling started, GET /v1/join answered $status; WebRTC data channel not exercised)";
		}
	}
}

//RakNet: ping it like a client would, with the stock tool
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
	$failures[] = "no RakNet ping reply from the server within 30s" . PHP_EOL . (string) @file_get_contents($pingStdout);
}else{
	info("RakNet ping reply: $payload");
	//MCPE;<motd>;<protocol>;<version>;<online>;<max>;<server id>;<sub motd>;<gamemode>;...
	$fields = explode(";", $payload, 32);
	if(count($fields) < 4){
		$failures[] = "malformed ping payload";
	}else{
		if((int) $fields[2] !== ProtocolInfo::CURRENT_PROTOCOL){
			$failures[] = "server advertises protocol {$fields[2]}, expected " . ProtocolInfo::CURRENT_PROTOCOL;
		}
		if($fields[3] !== ProtocolInfo::MINECRAFT_VERSION_NETWORK){
			$failures[] = "server advertises version {$fields[3]}, expected " . ProtocolInfo::MINECRAFT_VERSION_NETWORK;
		}
		$exercised[] = "RakNet (unconnected ping answered with protocol {$fields[2]} / {$fields[3]})";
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
}else{
	proc_close($server);
	if($serverExitCode !== 0){
		$failures[] = "server exited with code $serverExitCode";
	}
}

$log = (string) @file_get_contents(file_exists($serverLog) ? $serverLog : $serverStdout);
preg_match_all('/^.*\/(ERROR|CRITICAL|EMERGENCY|ALERT)\]:.*$/m', $log, $matches);
$errorLines = $matches[0];
if(!$hasWebRtc){
	//documented, expected startup error without ext-webrtc (src/fenix/network/NetherNetCheck.php)
	$expected = ["NetherNet transport is not running", "connect only through NetherNet", "Use a PHP binary that ships ext-webrtc"];
	$errorLines = array_values(array_filter($errorLines, function(string $line) use ($expected) : bool{
		foreach($expected as $needle){
			if(str_contains($line, $needle)){
				return false;
			}
		}
		return true;
	}));
}
if(count($errorLines) > 0){
	$failures[] = count($errorLines) . " error line(s) in the server log:" . PHP_EOL . implode(PHP_EOL, array_slice($errorLines, 0, 30));
}
if(preg_match('/Graceful shutdown|Stopping the server|Stopping other threads/i', $log) !== 1){
	$failures[] = "no shutdown message in the server log";
}

$notExercised = $hasWebRtc ? "" : "; NetherNet NOT exercised (this PHP binary has no ext-webrtc)";
if(count($failures) > 0){
	info("transports exercised: " . (count($exercised) > 0 ? implode(", ", $exercised) : "none") . $notExercised);
	fail(implode(PHP_EOL, $failures));
}

if(!$keepData && is_dir($dataDir)){
	(new Filesystem())->remove($dataDir);
}
printf("[boot-smoke] PASS: booted, stopped cleanly (%.1fs total). Transports exercised: %s%s" . PHP_EOL,
	microtime(true) - $started, implode(", ", $exercised), $notExercised);
exit(0);
