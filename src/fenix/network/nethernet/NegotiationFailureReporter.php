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

namespace pocketmine\fenix\network\nethernet;

use pocketmine\nethernet\server\ServerConfiguration;
use pocketmine\nethernet\transport\TransportState;
use pocketmine\YmlServerProperties;
use function array_filter;
use function array_slice;
use function array_values;
use function asort;
use function count;
use function implode;
use function microtime;
use function number_format;
use function sort;

/**
 * Logs a NetherNet connection that a client could not finish at WARNING, with a hint, instead of only at debug level.
 *
 * Offers cost a client nothing to send, so the warnings are rate limited: each client (told apart by the addresses it
 * offered) gets one warning per {@link self::CLIENT_INTERVAL} seconds, and at most {@link self::WARNING_LIMIT}
 * warnings are logged per {@link self::WARNING_WINDOW} seconds in total. Anything over that is logged at debug level
 * and counted in the next warning.
 */
final class NegotiationFailureReporter{

	public const CLIENT_INTERVAL = 600.0;
	public const WARNING_LIMIT = 5;
	public const WARNING_WINDOW = 600.0;
	private const MAX_TRACKED_CLIENTS = 256;
	/** Gathering only explains a missing answer after this long; a quicker close was something else. */
	private const SLOW_ANSWER_SECONDS = 2.0;

	/** @phpstan-var array<string, float> client => time of its last warning */
	private array $lastWarning = [];
	/** @phpstan-var list<float> */
	private array $warningTimes = [];
	private int $debugOnly = 0;

	/** @phpstan-var \Closure() : float */
	private \Closure $clock;

	/**
	 * @param string[]|null $advertisedAddresses transport.nethernet.advertise-addresses
	 * @phpstan-param list<string>|null $advertisedAddresses
	 * @phpstan-param \Closure() : bool       $isStopping true while the server shuts down (closing connections is expected then)
	 * @phpstan-param (\Closure() : float)|null $clock
	 */
	public function __construct(
		private readonly \Logger $logger,
		private readonly ?array $advertisedAddresses,
		private readonly \Closure $isStopping,
		?\Closure $clock = null
	){
		$this->clock = $clock ?? static fn() : float => microtime(true);
	}

	/**
	 * Returns the configuration with its peer connection factory wrapped, so that failed connections are reported to
	 * the configuration's logger. Called by NetherNetThread before a plugin's configurator runs; a configurator that
	 * installs its own factory is not observed.
	 *
	 * @phpstan-param \Closure() : bool $isStopping
	 */
	public static function observe(ServerConfiguration $configuration, \Closure $isStopping) : ServerConfiguration{
		$reporter = new self($configuration->logger, $configuration->advertisedAddresses, $isStopping);
		//every constructor parameter is a public property of the same name: copying them all by name keeps settings
		//that a newer NetherNet adds
		$arguments = [];
		foreach((new \ReflectionMethod(ServerConfiguration::class, "__construct"))->getParameters() as $parameter){
			$name = $parameter->getName();
			$arguments[$name] = $name === "transportFactory" ?
				new ObservedTransportFactory($configuration->transportFactory, $reporter) :
				(new \ReflectionProperty(ServerConfiguration::class, $name))->getValue($configuration);
		}
		$observed = (new \ReflectionClass(ServerConfiguration::class))->newInstanceArgs($arguments);
		if(!$observed instanceof ServerConfiguration){
			throw new \LogicException("Could not copy the NetherNet server configuration");
		}
		return $observed;
	}

	public function now() : float{
		return ($this->clock)();
	}

	public function report(NegotiationFailure $failure) : void{
		if(($this->isStopping)()){
			return;
		}
		$now = $this->now();
		$message = self::describe($failure, $this->advertisedAddresses);

		$this->warningTimes = array_values(array_filter($this->warningTimes, fn(float $time) : bool => $time > $now - self::WARNING_WINDOW));
		$this->lastWarning = array_filter($this->lastWarning, fn(float $time) : bool => $time > $now - self::CLIENT_INTERVAL);

		$addresses = $failure->clientAddresses;
		sort($addresses);
		$client = implode(",", $addresses);
		if(isset($this->lastWarning[$client]) || count($this->warningTimes) >= self::WARNING_LIMIT){
			$this->debugOnly++;
			$this->logger->debug($message);
			return;
		}

		$this->lastWarning[$client] = $now;
		if(count($this->lastWarning) > self::MAX_TRACKED_CLIENTS){
			asort($this->lastWarning);
			$this->lastWarning = array_slice($this->lastWarning, -self::MAX_TRACKED_CLIENTS, null, true);
		}
		$this->warningTimes[] = $now;

		if($this->debugOnly > 0){
			$message .= " (" . $this->debugOnly . " more failed connection(s) since the last warning were only logged at debug level.)";
			$this->debugOnly = 0;
		}
		$this->logger->warning($message);
	}

	/**
	 * @param string[]|null $advertisedAddresses
	 * @phpstan-param list<string>|null $advertisedAddresses
	 */
	public static function describe(NegotiationFailure $failure, ?array $advertisedAddresses) : string{
		//the candidates are whatever the client put in its offer (possibly private, possibly not its own)
		$join = count($failure->clientAddresses) > 0 ? "a join (offered candidates: " . implode(", ", $failure->clientAddresses) . ")" : "a join";
		$seconds = number_format($failure->seconds, 1);

		if(!$failure->answered){
			if($failure->seconds < self::SLOW_ANSWER_SECONDS){
				return "NetherNet: $join did not complete: the connection was closed before the server had prepared its answer (after $seconds s).";
			}
			return "NetherNet: $join did not complete: the server could not prepare its answer within $seconds s. " .
				"Hint: check " . YmlServerProperties::TRANSPORT_NETHERNET_ICE_SERVERS . " in pocketmine.yml; unreachable STUN/TURN servers delay the answer.";
		}

		if($failure->everConnected){
			$stage = match(count($failure->channels)){
				0 => "the peer connection was made, but the client opened no data channel",
				1 => "the client opened only the " . $failure->channels[0],
				default => "the client announced both data channels, but they did not open"
			};
		}else{
			$stage = match($failure->state){
				TransportState::FAILED => "the peer connection failed",
				TransportState::DISCONNECTED => "the peer connection was lost",
				TransportState::CLOSED => "the client closed the connection before it was established",
				default => "no ICE candidate pair worked, or the DTLS handshake did not finish"
			};
		}

		if($advertisedAddresses !== null){
			$hint = YmlServerProperties::TRANSPORT_NETHERNET_ADVERTISE_ADDRESSES . " is set to " . implode(", ", $advertisedAddresses) .
				"; make sure clients can reach that address over UDP.";
		}else{
			$offered = count($failure->serverAddresses) > 0 ? "this server offered " . implode(", ", $failure->serverAddresses) . "; " : "";
			$hint = $offered . "if players often have to retry, set " . YmlServerProperties::TRANSPORT_NETHERNET_ADVERTISE_ADDRESSES .
				" in pocketmine.yml to the one address they connect to.";
		}

		return "NetherNet: $join did not complete: $stage (after $seconds s). Hint: $hint";
	}
}
