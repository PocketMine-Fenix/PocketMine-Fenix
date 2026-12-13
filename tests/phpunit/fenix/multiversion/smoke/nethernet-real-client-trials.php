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
 * person at the client to press Play on the saved server, and reads the server log until the tester has joined, the
 * join has failed, or --wait seconds have passed. A tester who joined is kicked with a friendly message, so the client
 * goes back to the server list by itself, and the server is stopped. The conditions take turns, so that whatever
 * changes over time (other programs, the network) spreads over all of them:
 *
 *   A  default settings
 *   B  default settings plus the test plugin that sets NetherNet's data channel timeout to 15 s (a trial whose log
 *      does not show the plugin configuring NetherNet is recorded as invalid-plugin-not-active and left out of the
 *      table, since it really ran with the defaults)
 *   C  transport.nethernet.advertise-addresses set to the LAN address: --lan, or the address the person types when
 *      asked (the private addresses found are only listed, because WSL, Hyper-V, Docker and VPN adapters show up
 *      among them); without one, C is left out (an error when --conditions names C)
 *   D  transport.nethernet.advertise-addresses set to 127.0.0.1 (for a client on the same machine)
 *
 * Usage (from the repository root, with a PHP binary that has ext-webrtc):
 *   php tests/phpunit/fenix/multiversion/smoke/nethernet-real-client-trials.php [--php=PATH] [--trials=5]
 *       [--player=GAMERTAG] [--conditions=A,B,C,D] [--lan=IP] [--port=19132] [--wait=60] [--out=FOLDER]
 *       [--self-test[-delay=S]]
 *
 *   --php         PHP binary that runs the servers; default: the PHP_BINARY environment variable, else this PHP
 *   --trials      trials per condition (default 5)
 *   --player      the tester's gamertag (asked for when missing). The servers listen on every interface with no
 *                 whitelist, as the conditions need (C advertises the LAN address), so anyone on the network could
 *                 join: only this player counts, others are listed in results.json ("other_players")
 *   --conditions  conditions to run, in this order every round (default A,B,C,D)
 *   --wait        seconds to wait for the join after the server is ready (default 60)
 *   --out         folder for results.json and the log of every trial (default nethernet-trials-<date>-<time>); a
 *                 folder that already has a results.json or trial logs (round*.log) is refused
 *   --self-test   no person needed: the NetherNet join probe plays the client. The probe never logs in, so a trial
 *                 counts as joined once both data channels are open. Checks this script, not the game.
 *   --self-test-delay=S  the same, with the probe applying the answer S seconds late (more than 5 s makes the
 *                 server give up, which checks how a failed join is recorded)
 *
 * The servers listen on --port only (UDP for RakNet, TCP for NetherNet's HTTP signaling); like every NetherNet server
 * they also use NetherNet's LAN discovery port and short-lived UDP ports for each connection. The script refuses to
 * start while --port is in use, keeps each server's files in a new folder in the system temp folder that it deletes
 * after the trial, and writes nothing else apart from --out. A server that does not stop through its console within
 * 30 s is terminated, and killed 10 s later; only processes this script started are ever stopped. Ctrl+C stops the
 * current server and removes the temporary folders before exiting (a second Ctrl+C quits at once).
 */

namespace pocketmine\fenix\smoke\nethernet_real_client_trials;

use pocketmine\fenix\multiversion\smoke\NetherNetTrialObservation as Observation;
use function array_filter;
use function array_map;
use function array_slice;
use function array_unique;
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
use function fgets;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function filter_var;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function gethostbynamel;
use function gethostname;
use function getopt;
use function glob;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function mkdir;
use function pack;
use function pcntl_async_signals;
use function pcntl_signal;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function random_int;
use function realpath;
use function rmdir;
use function sapi_windows_set_ctrl_handler;
use function scandir;
use function sort;
use function sprintf;
use function str_contains;
use function str_pad;
use function str_replace;
use function str_starts_with;
use function stream_context_create;
use function stream_select;
use function stream_socket_client;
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
use const SIGINT;
use const SIGTERM;
use const STDIN;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;

require_once __DIR__ . DIRECTORY_SEPARATOR . "NetherNetTrialObservation.php";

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
/** Seconds a server gets to stop through its console, then to exit after it was terminated. */
const STOP_TIMEOUT = 30.0;
const TERMINATE_GRACE = 10.0;
const KICK_MESSAGE = "Trial finished, thank you! / Prueba terminada, gracias";
/** RakNet's "offline message" magic, part of an unconnected ping. */
const RAKNET_MAGIC = "\x00\xff\xff\x00\xfe\xfe\xfe\xfe\xfd\xfd\xfd\xfd\x12\x34\x56\x78";

function say(string $line) : void{
	echo $line . PHP_EOL;
}

/**
 * Asks the person at the console; null when there is nobody to answer (end of input).
 */
function prompt(string $question) : ?string{
	echo $question;
	$answer = fgets(STDIN);
	return $answer === false ? null : trim($answer);
}

final class TrialError extends \RuntimeException{

}

final class TrialRunner{
	/** Set on Ctrl+C. Every waiting loop checks it, so the finally blocks stop the server and remove its files. */
	public static bool $interrupted = false;

	/** Outcome of a trial whose server never got ready; such trials are left out of the table. */
	private const SERVER_DID_NOT_START = "server-did-not-start";
	/** Lines of the log shown when a server exits before it is ready. */
	private const LOG_LINES_SHOWN = 15;

	/** @var list<array<string, mixed>> */
	private array $results = [];
	private ?string $pluginFolder = null;
	private ?string $plugin = null;

	/**
	 * @param list<string> $conditions
	 * @param string|null  $player     the tester's gamertag; null (self-test only): the first player counts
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
		private ?string $probeDelay,
		private ?string $player
	){}

	public function run(int $trials) : void{
		try{
			if(in_array("B", $this->conditions, true)){
				$this->buildPlugin();
			}
			say("[trials] $trials round(s) of " . implode(", ", array_map(fn(string $c) : string => "$c (" . $this->settings($c) . ")", $this->conditions)) . ", port $this->port");
			if(!$this->selfTest){
				say("[trials] Only $this->player counts as the tester. / Solo cuenta $this->player como quien prueba.");
				say("[trials] Leave Minecraft on the Servers tab, on the saved server 127.0.0.1 port $this->port. / Deja Minecraft en la pestaña Servidores, en el servidor guardado 127.0.0.1 puerto $this->port.");
			}
			for($round = 1; $round <= $trials; ++$round){
				foreach($this->conditions as $condition){
					self::checkInterrupted();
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

	private static function checkInterrupted() : void{
		if(self::$interrupted){
			throw new TrialError("interrupted (Ctrl+C); the trial's server was stopped and its temporary folder removed");
		}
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

		//both streams append: two handles writing the same file from offset 0 would overwrite each other's lines
		$log = $data . DIRECTORY_SEPARATOR . "console.log";
		$server = proc_open([
			$this->php, $this->root . DIRECTORY_SEPARATOR . "src" . DIRECTORY_SEPARATOR . "PocketMine.php",
			"--no-wizard", "--disable-ansi", "--disable-readline", "--data=$data", "--plugins=$plugins",
			"--server-port=$this->port", "--enable-ipv6=off", "--motd=Fenix NetherNet trial",
			"--anonymous-statistics.enabled=0", "--auto-report.enabled=0", "--auto-updater.enabled=0",
			"--settings.enable-dev-builds=1", "--debug.level=2",
		], [0 => ["pipe", "r"], 1 => ["file", $log, "a"], 2 => ["file", $log, "a"]], $pipes, $this->root);
		if(!is_resource($server)){
			throw new TrialError("could not start the server");
		}
		$console = $pipes[0];
		$probe = null;
		$result = [
			"round" => $round,
			"condition" => $condition,
			"settings" => $this->settings($condition),
			"tester" => $this->player,
			"started" => date("c"),
			"outcome" => self::SERVER_DID_NOT_START,
		];
		$observation = new Observation();
		try{
			if($this->waitUntilReady($server, $log)){
				if($this->selfTest){
					$probeLog = $data . DIRECTORY_SEPARATOR . "probe.txt";
					$probe = proc_open([$this->php, __DIR__ . DIRECTORY_SEPARATOR . "nethernet-join-probe.php", "--port=$this->port", "--attempts=1", ...($this->probeDelay !== null ? ["--delay-answer=$this->probeDelay"] : [])],
						[0 => ["pipe", "r"], 1 => ["file", $probeLog, "a"], 2 => ["file", $probeLog, "a"]], $probePipes, $this->root);
				}else{
					say("");
					say(">>> Round $round, condition $condition: press Play now on 127.0.0.1 / Ronda $round, condición $condition: pulsa Jugar ahora en 127.0.0.1");
				}
				[$outcome, $observation] = $this->watch($log);
				$result["outcome"] = $observation->validatedOutcome($outcome, $condition === "B");
				if($result["outcome"] !== $outcome){
					$result["observed_outcome"] = $outcome;
				}
				if($observation->player !== null){
					fwrite($console, "kick \"" . str_replace("\"", "", $observation->player) . "\" " . KICK_MESSAGE . "\n");
					usleep(2_000_000);
				}
			}
		}finally{
			if(is_resource($probe)){
				self::terminate($probe);
			}
			$result["stopped"] = self::stop($server, $console);
			//never overwrite a log: main() refuses a folder with trial logs, and a name taken meanwhile gets a number
			$kept = $this->out . DIRECTORY_SEPARATOR . sprintf("round%02d-%s.log", $round, $condition);
			for($n = 2; file_exists($kept); ++$n){
				$kept = $this->out . DIRECTORY_SEPARATOR . sprintf("round%02d-%s-%d.log", $round, $condition, $n);
			}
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
			"other_players" => $observation->otherPlayers,
			"warning" => $observation->warning,
			"offer_details" => $observation->offers,
		];
	}

	/**
	 * @param resource $server
	 */
	private function waitUntilReady($server, string $log) : bool{
		$deadline = microtime(true) + START_TIMEOUT;
		while(microtime(true) < $deadline){
			self::checkInterrupted();
			//read the status before the log, so that a server that wrote "Done" and then exited is still seen as ready
			$status = proc_get_status($server);
			$text = file_get_contents($log);
			if(is_string($text) && str_contains($text, "Done (") && str_contains($text, "Started HTTP signaling on")){
				return true;
			}
			if(!$status["running"]){
				$lines = array_values(array_filter(self::lines($log), fn(string $line) : bool => trim($line) !== ""));
				say("[trials] the server exited before it was ready (exit code " . $status["exitcode"] . "); the end of its log (all of it is kept in $this->out):");
				foreach(array_slice($lines, -self::LOG_LINES_SHOWN) as $line){
					say("    | $line");
				}
				return false;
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
			self::checkInterrupted();
			$observation = Observation::fromLog(self::lines($log), $this->player);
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
	 * Stops the server through its console; if it has not exited after STOP_TIMEOUT, terminates it. Returns how it
	 * stopped.
	 *
	 * @param resource $server
	 * @param resource $console
	 */
	private static function stop($server, $console) : string{
		@fwrite($console, "stop\n");
		$stopped = self::waitForExit($server, STOP_TIMEOUT);
		@fclose($console);
		if($stopped){
			proc_close($server);
			return "stop";
		}
		return self::terminate($server);
	}

	/**
	 * Terminates a process this script started (SIGTERM; TerminateProcess on Windows), then kills it (SIGKILL) if it
	 * has not exited after TERMINATE_GRACE. It never waits forever: a process that survives even that is left alone
	 * and reported. Returns how it stopped.
	 *
	 * @param resource $process
	 */
	private static function terminate($process) : string{
		if(!proc_get_status($process)["running"]){
			proc_close($process);
			return "exited";
		}
		proc_terminate($process);
		if(self::waitForExit($process, TERMINATE_GRACE)){
			proc_close($process);
			return "terminated";
		}
		proc_terminate($process, 9); //SIGKILL (ext-pcntl, which defines the constant, is often missing)
		if(self::waitForExit($process, 5.0)){
			proc_close($process);
			return "killed";
		}
		$pid = proc_get_status($process)["pid"];
		say("[trials] WARNING: process $pid (started by this script) did not exit after it was killed; stop it by hand");
		return "still-running (pid $pid)";
	}

	/**
	 * @param resource $process
	 */
	private static function waitForExit($process, float $seconds) : bool{
		$deadline = microtime(true) + $seconds;
		while(proc_get_status($process)["running"]){
			if(microtime(true) >= $deadline){
				return false;
			}
			usleep(200_000);
		}
		return true;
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
		if(is_array($result["other_players"] ?? null) && count($result["other_players"]) > 0){
			$times[] = "other players joined, not counted: " . implode(", ", array_map(fn(mixed $name) : string => self::text($name), $result["other_players"]));
		}
		return $text . (count($times) > 0 ? ", " . implode(", ", $times) : "");
	}

	private static function text(mixed $value) : string{
		return is_int($value) || is_string($value) ? (string) $value : "-";
	}

	private function printTable() : void{
		say("");
		say(str_pad("Condition", 36) . str_pad("Joined at once", 16) . str_pad("After retry", 13) . str_pad("Failed", 8) . str_pad("Other", 7) . "Median ms: offer->answer / answer->channels");
		$invalid = 0;
		$notStarted = 0;
		foreach($this->conditions as $condition){
			$all = array_values(array_filter($this->results, fn(array $r) : bool => $r["condition"] === $condition));
			$invalid += count(array_filter($all, fn(array $r) : bool => $r["outcome"] === Observation::INVALID_PLUGIN_NOT_ACTIVE));
			$notStarted += count(array_filter($all, fn(array $r) : bool => $r["outcome"] === self::SERVER_DID_NOT_START));
			//neither kind tells anything about joining under this condition
			$rows = array_values(array_filter($all, fn(array $r) : bool => $r["outcome"] !== Observation::INVALID_PLUGIN_NOT_ACTIVE && $r["outcome"] !== self::SERVER_DID_NOT_START));
			$count = fn(string $outcome) : int => count(array_filter($rows, fn(array $r) : bool => $r["outcome"] === $outcome));
			$joined = $count("joined");
			$retried = $count("joined-after-retry");
			$failed = $count("failed");
			say(str_pad("$condition " . CONDITIONS[$condition], 36) . str_pad("$joined / " . count($rows), 16) . str_pad((string) $retried, 13) .
				str_pad((string) $failed, 8) . str_pad((string) (count($rows) - $joined - $retried - $failed), 7) .
				self::median($rows, "offer_to_answer_ms") . " / " . self::median($rows, "answer_to_channels_ms"));
		}
		if($invalid > 0){
			say("[trials] $invalid trial(s) of condition B are not in the table: the log does not show the timeout test plugin configuring NetherNet (\"Data channel timeout: 15 s\"), so they ran with the defaults (" . Observation::INVALID_PLUGIN_NOT_ACTIVE . " in results.json).");
		}
		if($notStarted > 0){
			say("[trials] $notStarted trial(s) are not in the table because their server did not start (" . self::SERVER_DID_NOT_START . " in results.json; see their logs).");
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
		//without SO_REUSEADDR, which PHP sets on server sockets by default and which lets a bind succeed on a port in use
		$context = stream_context_create(["socket" => ["so_reuseaddr" => false]]);
		foreach([["udp://0.0.0.0:$port", STREAM_SERVER_BIND], ["tcp://0.0.0.0:$port", STREAM_SERVER_BIND | STREAM_SERVER_LISTEN]] as [$address, $flags]){
			$socket = @stream_socket_server($address, $errno, $errstr, $flags, $context);
			if($socket === false){
				return false;
			}
			fclose($socket);
		}
		//on Windows those binds can still succeed while another program uses the port, so ask the port itself: a
		//NetherNet server accepts TCP connections on it, a RakNet server answers a ping
		$client = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 1.0);
		if($client !== false){
			fclose($client);
			return false;
		}
		return !self::answersRakNetPing($port);
	}

	private static function answersRakNetPing(int $port) : bool{
		$socket = @stream_socket_client("udp://127.0.0.1:$port", $errno, $errstr);
		if($socket === false){
			return false;
		}
		try{
			if(@fwrite($socket, "\x01" . pack("J", 0) . RAKNET_MAGIC . pack("J", random_int(1, PHP_INT_MAX))) === false){
				return false;
			}
			$read = [$socket];
			$write = $except = null;
			if(@stream_select($read, $write, $except, 0, 500_000) !== 1){
				return false;
			}
			$answer = @fread($socket, 65535);
			return is_string($answer) && $answer !== "" && $answer[0] === "\x1c";
		}finally{
			fclose($socket);
		}
	}

	private static function newTempFolder(string $prefix) : string{
		$folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(6));
		if(!mkdir($folder)){
			throw new TrialError("could not create $folder");
		}
		return $folder;
	}

	/**
	 * Deletes a folder this script created, with everything in it. Links are removed, never followed: a symbolic link
	 * (or, on Windows, a junction) inside the folder, which a plugin or the server could have made, must not lead the
	 * deletion out of it. PHP on Windows sees a junction as neither a link nor a folder, so anything that is not a
	 * folder is removed as an entry, and as a second guard a folder whose real path is not inside the folder being
	 * deleted is removed as an entry too.
	 *
	 * @param string|null $root real path of the folder the deletion started at (null: $path itself)
	 */
	private static function removeTree(string $path, ?string $root = null) : void{
		if(is_link($path) || !is_dir($path)){
			self::removeEntry($path);
			return;
		}
		$real = realpath($path);
		$root ??= $real;
		if($real === false || $root === false || ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR))){
			self::removeEntry($path);
			return;
		}
		$entries = scandir($path);
		foreach(is_array($entries) ? $entries : [] as $entry){
			if($entry !== "." && $entry !== ".."){
				self::removeTree($path . DIRECTORY_SEPARATOR . $entry, $root);
			}
		}
		@rmdir($path);
	}

	/**
	 * Removes a file or a link itself, never what a link points to: unlink() for a file, a link to a file and any link
	 * outside Windows; rmdir() for a link to a folder or a junction on Windows (it removes the link without entering
	 * it, and it never removes a folder that still has something in it).
	 */
	private static function removeEntry(string $path) : void{
		if(!@unlink($path)){
			@rmdir($path);
		}
	}
}

/**
 * The private IPv4 addresses of this machine (loopback and 100.64.0.0/10, which VPNs such as Tailscale use, are
 * skipped). WSL, Hyper-V, Docker and other VPN adapters have private addresses too, so this is only a list to show.
 *
 * @return list<string>
 */
function privateAddresses() : array{
	$host = gethostname();
	$addresses = $host !== false ? gethostbynamel($host) : false;
	return array_values(array_unique(array_filter(
		is_array($addresses) ? $addresses : [],
		fn(string $address) : bool => preg_match('/^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.)/', $address) === 1
	)));
}

/**
 * Asks for the address condition C advertises; null when the person leaves it empty or nobody answers.
 *
 * @param list<string> $found
 */
function askLanAddress(array $found) : ?string{
	say("[trials] Condition C advertises this computer's LAN address to the client. / La condición C anuncia al cliente la dirección LAN de este equipo.");
	say("[trials] Private IPv4 addresses found / Direcciones IPv4 privadas encontradas: " . (count($found) > 0 ? implode(", ", $found) : "-"));
	say("[trials] Adapters of WSL, Hyper-V, Docker or a VPN can be among them, so none is picked for you. / Entre ellas puede haber adaptadores de WSL, Hyper-V, Docker o una VPN, así que no se elige ninguna por ti.");
	while(true){
		$answer = prompt("Address the game's device reaches this computer on (Enter: leave C out) / Dirección con la que el dispositivo del juego llega a este equipo (Intro: sin C): ");
		if($answer === null || $answer === ""){
			return null;
		}
		if(filter_var($answer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false){
			return $answer;
		}
		say("[trials] not an IPv4 address / no es una dirección IPv4");
	}
}

/**
 * Ctrl+C sets TrialRunner::$interrupted, so that the trial in progress stops its server and removes its temporary
 * folders; a second Ctrl+C quits at once. Without a way to catch it (no ext-pcntl outside Windows), Ctrl+C ends the
 * script as before and the temporary folders stay behind in the system temp folder.
 */
function stopOnCtrlC() : void{
	$handler = function() : void{
		if(TrialRunner::$interrupted){
			exit(130);
		}
		TrialRunner::$interrupted = true;
		say("");
		say("[trials] Ctrl+C: stopping the server and cleaning up (Ctrl+C again quits at once) / deteniendo el servidor y limpiando");
	};
	if(function_exists('sapi_windows_set_ctrl_handler')){
		sapi_windows_set_ctrl_handler(fn(int $event) => $handler());
	}elseif(function_exists('pcntl_async_signals') && function_exists('pcntl_signal')){
		pcntl_async_signals(true);
		pcntl_signal(SIGINT, fn(int $signal) => $handler());
		pcntl_signal(SIGTERM, fn(int $signal) => $handler());
	}
}

function main() : int{
	$options = getopt("", ["php:", "trials:", "player:", "conditions:", "lan:", "port:", "wait:", "out:", "self-test", "self-test-delay:"]);
	$options = is_array($options) ? $options : [];
	$option = fn(string $name, string $default) : string => isset($options[$name]) && is_string($options[$name]) ? $options[$name] : $default;
	$environmentPhp = getenv("PHP_BINARY");
	$php = $option("php", is_string($environmentPhp) && $environmentPhp !== "" ? $environmentPhp : PHP_BINARY);
	$probeDelay = isset($options["self-test-delay"]) ? (string) (float) $option("self-test-delay", "0") : null;
	$selfTest = isset($options["self-test"]) || $probeDelay !== null;
	$lan = $option("lan", "") !== "" ? $option("lan", "") : null;
	if($lan !== null && filter_var($lan, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false){
		say("[trials] ERROR: --lan must be an IPv4 address");
		return 1;
	}
	$conditionsGiven = isset($options["conditions"]);
	$conditions = array_values(array_filter(
		array_map(fn(string $c) : string => strtoupper(trim($c)), explode(",", $option("conditions", "A,B,C,D"), limit: 16)),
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
	$player = trim($option("player", ""));
	$player = $player !== "" ? $player : null;
	if($player !== null && preg_match('/^[^"\x00-\x1f\x7f]{1,32}$/', $player) !== 1){
		say("[trials] ERROR: --player must be a gamertag of 1 to 32 characters without quotes");
		return 1;
	}
	$port = (int) $option("port", "19132");
	$out = $option("out", "nethernet-trials-" . date("Ymd-His"));
	$earlierLogs = is_dir($out) ? glob($out . DIRECTORY_SEPARATOR . "round*.log") : [];
	if(is_file($out . DIRECTORY_SEPARATOR . "results.json") || (is_array($earlierLogs) && count($earlierLogs) > 0)){
		say("[trials] ERROR: $out already has results.json or trial logs (round*.log) from an earlier run; choose another --out folder");
		return 1;
	}

	exec(escapeshellarg($php) . " -r " . escapeshellarg("exit(extension_loaded('webrtc') ? 0 : 3);"), $ignored, $code);
	if($code !== 0){
		say("[trials] ERROR: $php is not a PHP binary with ext-webrtc; pass the one from axolotl-pm/PHP-Binaries with --php=PATH");
		return 1;
	}
	if(!TrialRunner::portIsFree($port)){
		say("[trials] ERROR: port $port is in use (UDP or TCP); stop whatever uses it first");
		return 1;
	}

	if(in_array("C", $conditions, true) && $lan === null){
		if(!$selfTest){
			$lan = askLanAddress(privateAddresses());
		}
		if($lan === null){
			if($conditionsGiven){
				say("[trials] ERROR: condition C needs the server's LAN IPv4 address: pass --lan=IP");
				return 1;
			}
			say("[trials] Condition C is left out: no LAN address (pass --lan=IP to include it)");
			$conditions = array_values(array_filter($conditions, fn(string $c) : bool => $c !== "C"));
		}
	}
	if($player === null && !$selfTest){
		say("[trials] Only the tester's joins count; anyone else who joins is listed but not counted. / Solo cuentan las entradas de quien prueba; las de otros se anotan pero no cuentan.");
		$player = prompt("Your gamertag, as the game shows it / Tu gamertag, tal como lo muestra el juego: ");
		if($player === null || preg_match('/^[^"\x00-\x1f\x7f]{1,32}$/', $player) !== 1){
			say("[trials] ERROR: the tester's gamertag is needed (or pass --player=GAMERTAG)");
			return 1;
		}
	}

	if(!is_dir($out) && !@mkdir($out, 0777, true)){
		say("[trials] ERROR: cannot create $out");
		return 1;
	}

	stopOnCtrlC();
	$runner = new TrialRunner(dirname(__DIR__, 5), $php, $port, max(10, (int) $option("wait", "60")), $conditions, $lan, $out, $selfTest, $probeDelay, $player);
	try{
		$runner->run(max(1, (int) $option("trials", "5")));
	}catch(TrialError $e){
		say("[trials] ERROR: " . $e->getMessage());
		return 1;
	}
	return 0;
}

exit(main());
