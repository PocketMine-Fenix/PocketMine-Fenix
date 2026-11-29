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
 * Assisted NetherNet first-join trials with the real Minecraft client (TESTING.md, section 7). Test only.
 *
 * Every trial starts a fresh server from source (new data folder, clean log), waits until it is ready, tells the
 * person at the client to press Play on the saved server, and reads the server log until the player has joined, the
 * join has failed, or --wait seconds have passed. A player who joined is kicked with a friendly message, so the client
 * goes back to the server list by itself, and the server is stopped. The conditions take turns, so that whatever
 * changes over time (other programs, the network) spreads over all of them:
 *
 *   A  default settings
 *   B  default settings plus the test plugin that sets NetherNet's data channel timeout to 15 s
 *   C  transport.nethernet.advertise-addresses set to the LAN address (--lan, or the first private IPv4 found)
 *   D  transport.nethernet.advertise-addresses set to 127.0.0.1 (for a client on the same machine)
 *
 * Usage (from the repository root, with a PHP binary that has ext-webrtc):
 *   php tests/phpunit/fenix/multiversion/smoke/nethernet-real-client-trials.php [--php=PATH] [--trials=5]
 *       [--conditions=A,B,C,D] [--lan=IP] [--port=19132] [--wait=60] [--out=FOLDER] [--self-test[-delay=S]]
 *
 *   --php         PHP binary that runs the servers; default: the PHP_BINARY environment variable, else this PHP
 *   --trials      trials per condition (default 5)
 *   --conditions  conditions to run, in this order every round (default A,B,C,D; A,B,D when no LAN address is found)
 *   --wait        seconds to wait for the join after the server is ready (default 60)
 *   --out         folder for results.json and the log of every trial (default nethernet-trials-<date>-<time>)
 *   --self-test   no person needed: the NetherNet join probe plays the client. The probe never logs in, so a trial
 *                 counts as joined once both data channels are open. Checks this script, not the game.
 *   --self-test-delay=S  the same, with the probe applying the answer S seconds late (more than 5 s makes the
 *                 server give up, which checks how a failed join is recorded)
 *
 * The servers listen on --port only (UDP for RakNet, TCP for NetherNet's HTTP signaling); like every NetherNet server
 * they also use NetherNet's LAN discovery port and short-lived UDP ports for each connection. The script refuses to
 * start while --port is in use, keeps each server's files in a new folder in the system temp folder that it deletes
 * after the trial, and writes nothing else apart from --out.
 */

namespace pocketmine\fenix\smoke\nethernet_real_client_trials;

use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function copy;
use function count;
use function date;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filter_var;
use function fwrite;
use function getenv;
use function gethostbynamel;
use function gethostname;
use function getopt;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function mkdir;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function realpath;
use function rmdir;
use function round;
use function scandir;
use function sort;
use function sprintf;
use function str_contains;
use function str_pad;
use function str_replace;
use function stream_socket_server;
use function strtoupper;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function usleep;
use const DIRECTORY_SEPARATOR;
use const FILTER_FLAG_IPV4;
use const FILTER_VALIDATE_IP;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_BINARY;
use const PHP_EOL;
use const PHP_INT_MAX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;

const CONDITIONS = [
	"A" => "defaults",
	"B" => "defaults + channel timeout 15 s",
	"C" => "advertise-addresses: LAN",
	"D" => "advertise-addresses: 127.0.0.1",
];

/** Seconds a server gets to start (it generates a new world every time). */
const START_TIMEOUT = 120.0;
/** After a failed negotiation, how long the log must stay quiet before the trial counts as failed. */
const QUIET_AFTER_FAILURE = 15.0;
const KICK_MESSAGE = "Trial finished, thank you! / Prueba terminada, gracias";

function say(string $line) : void{
	echo $line . PHP_EOL;
}

final class TrialError extends \RuntimeException{

}

/**
 * What one trial's server log says about the join.
 */
final class Observation{
	public ?string $player = null;
	public bool $sessionOpened = false;
	public int $failedNegotiations = 0;
	public ?string $failureReason = null;
	public ?string $warning = null;
	public ?string $warningStage = null;
	public bool $timeoutPluginActive = false;
	/** Number of log lines about the join so far; it grows whenever the client does something. */
	public int $events = 0;
	/**
	 * Every POST /v1/join/<id> (one per offer the client sent), in order.
	 * @var list<array{status: int, offer_to_answer_ms: int|null, answer_to_channels_ms: int|null}>
	 */
	public array $offers = [];

	/**
	 * @param list<string> $lines
	 */
	public static function fromLog(array $lines) : self{
		$observation = new self();
		/** @var array<string, float> $requestStart when the request now being read on each signaling connection began */
		$requestStart = [];
		$lastAnswer = null;
		foreach($lines as $line){
			$time = self::lineTime($line);
			if(preg_match('/Signaling connection opened from (\S+)/', $line, $m) === 1){
				++$observation->events;
				if($time !== null){
					$requestStart[$m[1]] = $time;
				}
			}elseif(preg_match('/(\S+): (\S+) (\S+) -> (\d{3})/', $line, $m) === 1){
				//a connection may carry several requests (GET /v1/join first, then the offer): the next one starts after this response
				$peer = $m[1];
				$start = $requestStart[$peer] ?? null;
				if($time !== null){
					$requestStart[$peer] = $time;
				}
				if($m[2] === "POST" && preg_match('#^/v1/join/#', $m[3]) === 1){
					++$observation->events;
					$observation->offers[] = [
						"status" => (int) $m[4],
						"offer_to_answer_ms" => $start !== null && $time !== null ? self::milliseconds($time - $start) : null,
						"answer_to_channels_ms" => null,
					];
					$lastAnswer = (int) $m[4] === 200 ? $time : null;
				}
			}elseif(preg_match('/Session \d+ opened for network id/', $line) === 1){
				++$observation->events;
				$observation->sessionOpened = true;
				$last = count($observation->offers) - 1;
				if($last >= 0 && $lastAnswer !== null && $time !== null && $observation->offers[$last]["answer_to_channels_ms"] === null){
					$observation->offers[$last]["answer_to_channels_ms"] = self::milliseconds($time - $lastAnswer);
				}
			}elseif(preg_match('/Negotiation for \S+ failed: (.*)$/', $line, $m) === 1){
				++$observation->events;
				++$observation->failedNegotiations;
				$observation->failureReason ??= trim($m[1]);
			}elseif(preg_match('/(NetherNet: a join .*? did not complete: (.*))$/', $line, $m) === 1){
				++$observation->events;
				$observation->warning ??= trim($m[1]);
				if($observation->warningStage === null){
					$stage = preg_replace('/ \(after [^)]*\)\..*$/', "", $m[2]);
					$observation->warningStage = trim(is_string($stage) ? $stage : $m[2]);
				}
			}elseif(preg_match('/\]: (.+?)\[\/[^\]]*\] logged in with entity id/', $line, $m) === 1){
				++$observation->events;
				$observation->player ??= $m[1];
			}elseif(str_contains($line, "Data channel timeout: 15")){
				$observation->timeoutPluginActive = true;
			}
		}
		return $observation;
	}

	/**
	 * Seconds since midnight of a log line's "[HH:MM:SS.mmm]" timestamp, or null.
	 */
	private static function lineTime(string $line) : ?float{
		if(preg_match('/^\[(\d{2}):(\d{2}):(\d{2})\.(\d{3})\]/', $line, $m) !== 1){
			return null;
		}
		return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3] + (int) $m[4] / 1000;
	}

	private static function milliseconds(float $seconds) : int{
		return (int) round(max(0.0, $seconds) * 1000);
	}

	public function failed() : bool{
		if($this->failedNegotiations > 0 || $this->warning !== null){
			return true;
		}
		foreach($this->offers as $offer){
			if($offer["status"] !== 200){
				return true;
			}
		}
		return false;
	}
}

final class TrialRunner{
	/** @var list<array<string, mixed>> */
	private array $results = [];
	private ?string $pluginFolder = null;
	private ?string $plugin = null;

	/**
	 * @param list<string> $conditions
	 */
	public function __construct(
		private string $root,
		private string $php,
		private int $port,
		private float $wait,
		private array $conditions,
		private ?string $lan,
		private string $out,
		private bool $selfTest,
		private ?string $probeDelay
	){}

	public function run(int $trials) : void{
		try{
			if(in_array("B", $this->conditions, true)){
				$this->buildPlugin();
			}
			say("[trials] $trials round(s) of " . implode(", ", array_map(fn(string $c) : string => "$c (" . $this->settings($c) . ")", $this->conditions)) . ", port $this->port");
			if(!$this->selfTest){
				say("[trials] Leave Minecraft on the Servers tab, on the saved server 127.0.0.1 port $this->port. / Deja Minecraft en la pestaña Servidores, en el servidor guardado 127.0.0.1 puerto $this->port.");
			}
			for($round = 1; $round <= $trials; ++$round){
				foreach($this->conditions as $condition){
					if(!self::portIsFree($this->port)){
						throw new TrialError("port $this->port is still in use after the previous trial");
					}
					$result = $this->trial($round, $condition);
					$this->results[] = $result;
					$this->writeResults();
					say(sprintf("[trials] round %d, %s: %s", $round, $condition, self::describe($result)));
				}
			}
		}finally{
			if($this->pluginFolder !== null){
				self::removeTree($this->pluginFolder);
			}
		}
		$this->printTable();
	}

	private function settings(string $condition) : string{
		return CONDITIONS[$condition] . ($condition === "C" ? " ($this->lan)" : "");
	}

	private function buildPlugin() : void{
		$this->pluginFolder = self::newTempFolder("fenix-trial-plugin-");
		$builder = __DIR__ . DIRECTORY_SEPARATOR . "build-nethernet-timeout-plugin.php";
		$process = proc_open([$this->php, "-d", "phar.readonly=0", $builder], [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes, $this->pluginFolder);
		if(!is_resource($process)){
			throw new TrialError("could not run the plugin builder");
		}
		foreach($pipes as $pipe){
			fclose($pipe);
		}
		$code = proc_close($process);
		$plugin = $this->pluginFolder . DIRECTORY_SEPARATOR . "FenixNetherNetTimeout.phar";
		if($code !== 0 || !is_file($plugin)){
			throw new TrialError("could not build the timeout test plugin (exit code $code)");
		}
		$this->plugin = $plugin;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function trial(int $round, string $condition) : array{
		$data = self::newTempFolder("fenix-trial-");
		try{
			return $this->trialIn($data, $round, $condition);
		}finally{
			self::removeTree($data);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function trialIn(string $data, int $round, string $condition) : array{
		$plugins = $data . DIRECTORY_SEPARATOR . "plugins";
		mkdir($plugins);
		$advertise = match($condition){
			"C" => "[$this->lan]",
			"D" => "[127.0.0.1]",
			default => null
		};
		if($advertise !== null){
			$yml = file_get_contents($this->root . DIRECTORY_SEPARATOR . "resources" . DIRECTORY_SEPARATOR . "pocketmine.yml");
			$replaced = 0;
			$yml = is_string($yml) ? preg_replace('/^    advertise-addresses:[ \t]*(?=\r?$)/m',"    advertise-addresses: $advertise", $yml, 1, $replaced) : null;
			if(!is_string($yml) || $replaced !== 1){
				throw new TrialError("could not set advertise-addresses in a copy of resources/pocketmine.yml");
			}
			file_put_contents($data . DIRECTORY_SEPARATOR . "pocketmine.yml", $yml);
		}
		if($condition === "B" && $this->plugin !== null){
			copy($this->plugin, $plugins . DIRECTORY_SEPARATOR . "FenixNetherNetTimeout.phar");
		}

		$log = $data . DIRECTORY_SEPARATOR . "console.log";
		$server = proc_open([
			$this->php, $this->root . DIRECTORY_SEPARATOR . "src" . DIRECTORY_SEPARATOR . "PocketMine.php",
			"--no-wizard", "--disable-ansi", "--disable-readline", "--data=$data", "--plugins=$plugins",
			"--server-port=$this->port", "--enable-ipv6=off", "--motd=Fenix NetherNet trial",
			"--anonymous-statistics.enabled=0", "--auto-report.enabled=0", "--auto-updater.enabled=0",
			"--settings.enable-dev-builds=1", "--debug.level=2",
		], [0 => ["pipe", "r"], 1 => ["file", $log, "w"], 2 => ["file", $log, "a"]], $pipes, $this->root);
		if(!is_resource($server)){
			throw new TrialError("could not start the server");
		}
		$console = $pipes[0];
		$probe = null;
		$result = [
			"round" => $round,
			"condition" => $condition,
			"settings" => $this->settings($condition),
			"started" => date("c"),
			"outcome" => "server-did-not-start",
		];
		$observation = new Observation();
		try{
			if($this->waitUntilReady($server, $log)){
				if($this->selfTest){
					$probeLog = $data . DIRECTORY_SEPARATOR . "probe.txt";
					$probe = proc_open([$this->php, __DIR__ . DIRECTORY_SEPARATOR . "nethernet-join-probe.php", "--port=$this->port", "--attempts=1", ...($this->probeDelay !== null ? ["--delay-answer=$this->probeDelay"] : [])],
						[0 => ["pipe", "r"], 1 => ["file", $probeLog, "w"], 2 => ["file", $probeLog, "a"]], $probePipes, $this->root);
				}else{
					say("");
					say(">>> Round $round, condition $condition: press Play now on 127.0.0.1 / Ronda $round, condición $condition: pulsa Jugar ahora en 127.0.0.1");
				}
				[$result["outcome"], $observation] = $this->watch($log);
				if($observation->player !== null){
					fwrite($console, "kick \"" . str_replace("\"", "", $observation->player) . "\" " . KICK_MESSAGE . "\n");
					usleep(2_000_000);
				}
			}
		}finally{
			if(is_resource($probe)){
				proc_terminate($probe);
				proc_close($probe);
			}
			$result["stopped"] = self::stop($server, $console);
			$kept = $this->out . DIRECTORY_SEPARATOR . sprintf("round%02d-%s.log", $round, $condition);
			if(is_file($log)){
				copy($log, $kept);
			}
			$result["log"] = $kept;
		}

		$joinedOffer = null;
		foreach($observation->offers as $offer){
			if($offer["answer_to_channels_ms"] !== null){
				$joinedOffer = $offer;
				break;
			}
		}
		return $result + [
			"stage" => $observation->warningStage ?? $observation->failureReason,
			"offers" => count($observation->offers),
			"failed_negotiations" => $observation->failedNegotiations,
			"offer_to_answer_ms" => ($observation->offers[0] ?? null)["offer_to_answer_ms"] ?? null,
			"answer_to_channels_ms" => $joinedOffer["answer_to_channels_ms"] ?? null,
			"transport" => $observation->sessionOpened ? "nethernet" : ($observation->player !== null ? "raknet" : null),
			"timeout_plugin_active" => $observation->timeoutPluginActive,
			"warning" => $observation->warning,
			"offer_details" => $observation->offers,
		];
	}

	/**
	 * @param resource $server
	 */
	private function waitUntilReady($server, string $log) : bool{
		$deadline = microtime(true) + START_TIMEOUT;
		while(microtime(true) < $deadline && proc_get_status($server)["running"]){
			$text = file_get_contents($log);
			if(is_string($text) && str_contains($text, "Done (") && str_contains($text, "Started HTTP signaling on")){
				return true;
			}
			usleep(200_000);
		}
		say("[trials] the server did not get ready within " . START_TIMEOUT . " s; its log is kept in $this->out");
		return false;
	}

	/**
	 * @return array{string, Observation}
	 */
	private function watch(string $log) : array{
		$deadline = microtime(true) + $this->wait;
		$events = 0;
		$lastEvent = microtime(true);
		while(true){
			$observation = Observation::fromLog(self::lines($log));
			$now = microtime(true);
			if($observation->events !== $events){
				$events = $observation->events;
				$lastEvent = $now;
			}
			if($observation->player !== null || ($this->selfTest && $observation->sessionOpened)){
				return [$observation->failed() ? "joined-after-retry" : "joined", $observation];
			}
			//the client may retry by itself after a failure: the trial ends once it has stopped trying
			if(($observation->failed() && $now - $lastEvent > QUIET_AFTER_FAILURE) || $now > $deadline){
				break;
			}
			usleep(200_000);
		}
		if($observation->failed()){
			return ["failed", $observation];
		}
		if($observation->sessionOpened){
			return ["connected-no-login", $observation];
		}
		return [count($observation->offers) > 0 ? "no-result" : "no-attempt", $observation];
	}

	/**
	 * Stops the server through its console, or kills it after 30 s. Returns how it stopped.
	 *
	 * @param resource $server
	 * @param resource $console
	 */
	private static function stop($server, $console) : string{
		@fwrite($console, "stop\n");
		$deadline = microtime(true) + 30;
		while(microtime(true) < $deadline && proc_get_status($server)["running"]){
			usleep(200_000);
		}
		$how = "stop";
		if(proc_get_status($server)["running"]){
			proc_terminate($server);
			$how = "killed";
		}
		@fclose($console);
		proc_close($server);
		return $how;
	}

	private function writeResults() : void{
		file_put_contents($this->out . DIRECTORY_SEPARATOR . "results.json", json_encode($this->results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private static function describe(array $result) : string{
		$text = self::text($result["outcome"] ?? null);
		if(is_string($result["stage"] ?? null)){
			$text .= " (" . $result["stage"] . ")";
		}
		$times = [];
		if(is_int($result["offer_to_answer_ms"] ?? null)){
			$times[] = "answer " . $result["offer_to_answer_ms"] . " ms after the offer";
		}
		if(is_int($result["answer_to_channels_ms"] ?? null)){
			$times[] = "both channels open " . $result["answer_to_channels_ms"] . " ms after the answer";
		}
		return $text . (count($times) > 0 ? ", " . implode(", ", $times) : "");
	}

	private static function text(mixed $value) : string{
		return is_int($value) || is_string($value) ? (string) $value : "-";
	}

	private function printTable() : void{
		say("");
		say(str_pad("Condition", 36) . str_pad("Joined at once", 16) . str_pad("After retry", 13) . str_pad("Failed", 8) . str_pad("Other", 7) . "Median ms: offer->answer / answer->channels");
		foreach($this->conditions as $condition){
			$rows = array_values(array_filter($this->results, fn(array $r) : bool => $r["condition"] === $condition));
			$count = fn(string $outcome) : int => count(array_filter($rows, fn(array $r) : bool => $r["outcome"] === $outcome));
			$joined = $count("joined");
			$retried = $count("joined-after-retry");
			$failed = $count("failed");
			say(str_pad("$condition " . CONDITIONS[$condition], 36) . str_pad("$joined / " . count($rows), 16) . str_pad((string) $retried, 13) .
				str_pad((string) $failed, 8) . str_pad((string) (count($rows) - $joined - $retried - $failed), 7) .
				self::median($rows, "offer_to_answer_ms") . " / " . self::median($rows, "answer_to_channels_ms"));
		}
		say("");
		$folder = realpath($this->out);
		say("[trials] Raw results: " . ($folder !== false ? $folder : $this->out) . DIRECTORY_SEPARATOR . "results.json (the log of every trial is next to it)");
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private static function median(array $rows, string $key) : string{
		$values = [];
		foreach($rows as $row){
			$value = $row[$key] ?? null;
			if(is_int($value)){
				$values[] = $value;
			}
		}
		if(count($values) === 0){
			return "-";
		}
		sort($values);
		return (string) $values[intdiv(count($values), 2)];
	}

	/**
	 * @return list<string>
	 */
	private static function lines(string $file) : array{
		$contents = file_get_contents($file);
		return is_string($contents) ? explode("\n", str_replace("\r", "", $contents), limit: PHP_INT_MAX) : [];
	}

	public static function portIsFree(int $port) : bool{
		foreach([["udp://0.0.0.0:$port", STREAM_SERVER_BIND], ["tcp://0.0.0.0:$port", STREAM_SERVER_BIND | STREAM_SERVER_LISTEN]] as [$address, $flags]){
			$socket = @stream_socket_server($address, $errno, $errstr, $flags);
			if($socket === false){
				return false;
			}
			fclose($socket);
		}
		return true;
	}

	private static function newTempFolder(string $prefix) : string{
		$folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(6));
		if(!mkdir($folder)){
			throw new TrialError("could not create $folder");
		}
		return $folder;
	}

	private static function removeTree(string $path) : void{
		if(!is_dir($path)){
			if(file_exists($path)){
				@unlink($path);
			}
			return;
		}
		$entries = scandir($path);
		foreach(is_array($entries) ? $entries : [] as $entry){
			if($entry !== "." && $entry !== ".."){
				self::removeTree($path . DIRECTORY_SEPARATOR . $entry);
			}
		}
		@rmdir($path);
	}
}

function detectLanAddress() : ?string{
	$host = gethostname();
	$addresses = $host !== false ? gethostbynamel($host) : false;
	foreach(is_array($addresses) ? $addresses : [] as $address){
		//private ranges only; skips loopback and 100.64.0.0/10, which VPNs such as Tailscale use
		if(preg_match('/^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.)/', $address) === 1){
			return $address;
		}
	}
	return null;
}

function main() : int{
	$options = getopt("", ["php:", "trials:", "conditions:", "lan:", "port:", "wait:", "out:", "self-test", "self-test-delay:"]);
	$options = is_array($options) ? $options : [];
	$option = fn(string $name, string $default) : string => isset($options[$name]) && is_string($options[$name]) ? $options[$name] : $default;
	$environmentPhp = getenv("PHP_BINARY");
	$php = $option("php", is_string($environmentPhp) && $environmentPhp !== "" ? $environmentPhp : PHP_BINARY);
	$lan = $option("lan", "") !== "" ? $option("lan", "") : detectLanAddress();
	$conditions = array_values(array_filter(
		array_map(fn(string $c) : string => strtoupper(trim($c)), explode(",", $option("conditions", $lan !== null ? "A,B,C,D" : "A,B,D"), limit: 16)),
		fn(string $c) : bool => $c !== ""
	));
	if(count($conditions) === 0){
		say("[trials] ERROR: --conditions names no condition");
		return 1;
	}
	foreach($conditions as $condition){
		if(!isset(CONDITIONS[$condition])){
			say("[trials] ERROR: unknown condition $condition (use A, B, C or D)");
			return 1;
		}
	}
	if(in_array("C", $conditions, true) && ($lan === null || filter_var($lan, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)){
		say("[trials] ERROR: condition C needs the server's LAN IPv4 address: pass --lan=IP");
		return 1;
	}
	$port = (int) $option("port", "19132");
	$probeDelay = isset($options["self-test-delay"]) ? (string) (float) $option("self-test-delay", "0") : null;

	exec(escapeshellarg($php) . " -r " . escapeshellarg("exit(extension_loaded('webrtc') ? 0 : 3);"), $ignored, $code);
	if($code !== 0){
		say("[trials] ERROR: $php is not a PHP binary with ext-webrtc; pass the one from axolotl-pm/PHP-Binaries with --php=PATH");
		return 1;
	}
	if(!TrialRunner::portIsFree($port)){
		say("[trials] ERROR: port $port is in use (UDP or TCP); stop whatever uses it first");
		return 1;
	}
	$out = $option("out", "nethernet-trials-" . date("Ymd-His"));
	if(!is_dir($out) && !@mkdir($out, 0777, true)){
		say("[trials] ERROR: cannot create $out");
		return 1;
	}

	$runner = new TrialRunner(dirname(__DIR__, 5), $php, $port, max(10, (int) $option("wait", "60")), $conditions, $lan, $out, isset($options["self-test"]) || $probeDelay !== null, $probeDelay);
	try{
		$runner->run(max(1, (int) $option("trials", "5")));
	}catch(TrialError $e){
		say("[trials] ERROR: " . $e->getMessage());
		return 1;
	}
	return 0;
}

exit(main());
