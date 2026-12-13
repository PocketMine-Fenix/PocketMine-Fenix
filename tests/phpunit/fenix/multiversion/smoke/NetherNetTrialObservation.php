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

namespace pocketmine\fenix\multiversion\smoke;

use function count;
use function is_string;
use function max;
use function preg_match;
use function preg_replace;
use function round;
use function strtolower;
use function trim;

/**
 * What one trial's server log says about the join (nethernet-real-client-trials.php, TESTING.md section 7). Test only.
 *
 * It reads these lines, so a change to any of them in NetherNet or Fenix needs a change here (UPSTREAM.md, "NetherNet,
 * RakNet and PHP binaries"):
 *   - "Signaling connection opened from <peer>" and "<peer>: <METHOD> <path> -> <status>" (NetherNet, debug level 2)
 *   - "Session N opened for network id ..." and "Negotiation for <id> failed: <reason>" (NetherNet)
 *   - "NetherNet: a join (offered candidates: ...) did not complete: <stage> (after ...)..." (Fenix WARNING)
 *   - "<name>[/<address>] logged in with entity id ..." (PocketMine)
 *   - "Data channel timeout: 15 s" (the test plugin of condition B)
 * Every pattern is anchored to the logger's prefix ("[HH:MM:SS.mmm] [<thread>/<LEVEL>]: ") and to the thread that
 * writes the line, so a chat message or a /say ("[Server thread/INFO]: <name> ..." or "[Server] ...") cannot pass for
 * one of them. NetherNet's own lines may carry a "[component] " prefix after it (e.g. "[HTTP signaling] ").
 */
final class NetherNetTrialObservation{
	/** Outcome of a trial that needed the timeout test plugin when the plugin did not configure NetherNet. */
	public const INVALID_PLUGIN_NOT_ACTIVE = "invalid-plugin-not-active";

	/** The time at the start of every log line. */
	private const TIME = '\[\d{2}:\d{2}:\d{2}\.\d{3}\] ';
	/** Start of a pattern for a line of the NetherNet thread, any level, with or without a "[component] " prefix. */
	private const NETHERNET = '/^' . self::TIME . '\[NetherNet thread\/[A-Z]+\]: (?:\[[A-Za-z0-9 _-]+\] )?';

	/** The tester who logged in (or, with no tester name given, the first player who did), or null. */
	public ?string $player = null;
	/**
	 * Other players who logged in during the trial; they do not count as the tester joining.
	 * @var list<string>
	 */
	public array $otherPlayers = [];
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
	 * @param list<string> $lines  the server log, oldest line first
	 * @param string|null  $tester the tester's gamertag (compared without regard to case); null: the first player counts
	 */
	public static function fromLog(array $lines, ?string $tester = null) : self{
		$observation = new self();
		/** @var array<string, float> $requestStart when the request now being read on each signaling connection began */
		$requestStart = [];
		$lastAnswer = null;
		$previous = null;
		$dayOffset = 0;
		foreach($lines as $line){
			$time = self::lineTime($line);
			if($time !== null){
				//the log only has the time of day: a jump back of more than 12 hours is the clock passing midnight
				if($previous !== null && $time < $previous - 43200){
					$dayOffset += 86400;
				}
				$previous = $time;
				$time += $dayOffset;
			}
			if(preg_match(self::NETHERNET . 'Signaling connection opened from (\S+)$/', $line, $m) === 1){
				++$observation->events;
				if($time !== null){
					$requestStart[$m[1]] = $time;
				}
			}elseif(preg_match(self::NETHERNET . '(\S+): (\S+) (\S+) -> (\d{3})(?: |$)/', $line, $m) === 1){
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
			}elseif(preg_match(self::NETHERNET . 'Session \d+ opened for network id /', $line) === 1){
				++$observation->events;
				$observation->sessionOpened = true;
				$last = count($observation->offers) - 1;
				if($last >= 0 && $lastAnswer !== null && $time !== null && $observation->offers[$last]["answer_to_channels_ms"] === null){
					$observation->offers[$last]["answer_to_channels_ms"] = self::milliseconds($time - $lastAnswer);
				}
			}elseif(preg_match(self::NETHERNET . 'Negotiation for \S+ failed: (.*)$/', $line, $m) === 1){
				++$observation->events;
				++$observation->failedNegotiations;
				$observation->failureReason ??= trim($m[1]);
			}elseif(preg_match('/^' . self::TIME . '\[Server thread\/WARNING\]: (NetherNet: a join .*? did not complete: (.*))$/', $line, $m) === 1){
				++$observation->events;
				$observation->warning ??= trim($m[1]);
				if($observation->warningStage === null){
					$stage = preg_replace('/ \(after [^)]*\)\..*$/', "", $m[2]);
					$observation->warningStage = trim(is_string($stage) ? $stage : $m[2]);
				}
			}elseif(preg_match('/^' . self::TIME . '\[Server thread\/INFO\]: ([A-Za-z0-9_ ]{1,16})\[\/[^\]]*\] logged in with entity id /', $line, $m) === 1){
				if($observation->player === null && ($tester === null || strtolower($m[1]) === strtolower($tester))){
					++$observation->events;
					$observation->player = $m[1];
				}else{
					$observation->otherPlayers[] = $m[1];
				}
			}elseif(preg_match('/^' . self::TIME . '\[NetherNet thread\/NOTICE\]: Data channel timeout: 15 s$/', $line) === 1){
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

	/**
	 * The outcome to record. A trial whose condition needs the timeout test plugin is only valid when the log shows the
	 * plugin configured NetherNet: otherwise it ran with the defaults, and counting it would mix condition A's results
	 * into condition B's.
	 */
	public function validatedOutcome(string $outcome, bool $timeoutPluginNeeded) : string{
		if($timeoutPluginNeeded && !$this->timeoutPluginActive && $outcome !== "server-did-not-start"){
			return self::INVALID_PLUGIN_NOT_ACTIVE;
		}
		return $outcome;
	}
}
