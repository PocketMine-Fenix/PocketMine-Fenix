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

use pocketmine\nethernet\protocol\Reliability;
use pocketmine\nethernet\transport\MessageChannel;
use pocketmine\nethernet\transport\PeerTransport;
use pocketmine\nethernet\transport\TransportState;
use pocketmine\nethernet\utils\InternetAddress;
use function array_keys;
use function count;
use function filter_var;
use function preg_match;
use function preg_match_all;
use const FILTER_VALIDATE_IP;

/**
 * Passes every call through to the real peer connection and remembers how far it got, so that a connection the
 * client could not finish can be reported by {@link NegotiationFailureReporter} with something to act on. NetherNet
 * itself only logs "Peer did not open both data channels" at debug level.
 *
 * A connection counts as failed when it closes after the client's offer was accepted but before NetherNet took it
 * over with both data channels open (it asks for the remote address at that moment). A session that was established
 * and ends later is not a failure.
 */
final class ObservedPeerTransport implements PeerTransport{

	/** Enough to tell the client's networks apart in a log line, without letting an offer fill it. */
	private const MAX_ADDRESSES = 8;

	private ?float $offeredAt = null;
	private bool $answered = false;
	private bool $everConnected = false;
	/** Both data channels were open when NetherNet took the connection over (it then asks for the remote address). */
	private bool $established = false;
	private bool $closed = false;

	/** @phpstan-var array<string, true> */
	private array $clientAddresses = [];
	/** @phpstan-var array<string, true> */
	private array $serverAddresses = [];
	/**
	 * Data channels the client announced, by label.
	 * @phpstan-var array<string, MessageChannel>
	 */
	private array $channels = [];

	public function __construct(
		private readonly PeerTransport $transport,
		private readonly NegotiationFailureReporter $reporter
	){}

	public function setRemoteOffer(string $sdp) : void{
		$this->transport->setRemoteOffer($sdp);
		//only an offer the peer connection accepted starts a negotiation that can fail
		$this->offeredAt = $this->reporter->now();
		self::collectAddresses($sdp, $this->clientAddresses);
	}

	public function getLocalDescription() : ?string{
		$description = $this->transport->getLocalDescription();
		if($description !== null && !$this->answered){
			$this->answered = true;
			self::collectAddresses($description, $this->serverAddresses);
		}
		return $description;
	}

	public function isGatheringComplete() : bool{
		return $this->transport->isGatheringComplete();
	}

	public function addRemoteCandidate(string $candidate) : void{
		$this->transport->addRemoteCandidate($candidate);
		self::collectAddresses($candidate, $this->clientAddresses);
	}

	public function pollLocalCandidates() : array{
		$candidates = $this->transport->pollLocalCandidates();
		foreach($candidates as $candidate){
			self::collectAddresses($candidate, $this->serverAddresses);
		}
		return $candidates;
	}

	public function pollChannels() : array{
		$channels = $this->transport->pollChannels();
		foreach($channels as $channel){
			//bookkeeping must never lose channels the connection already handed over
			try{
				if($channel->getReliability() !== null){
					$this->channels[$channel->getLabel()] = $channel;
				}
			}catch(\Throwable){
				//not recorded; NetherNet itself deals with the channel
			}
		}
		return $channels;
	}

	public function getState() : TransportState{
		$state = $this->transport->getState();
		if($state === TransportState::CONNECTED){
			$this->everConnected = true;
		}
		return $state;
	}

	public function hasLostConnectivity() : bool{
		return $this->transport->hasLostConnectivity();
	}

	public function getRemoteAddress() : ?InternetAddress{
		$address = $this->transport->getRemoteAddress();
		if($address !== null && !$this->established && $this->bothChannelsOpen()){
			$this->established = true;
		}
		return $address;
	}

	public function getRoundTripTime() : ?int{
		return $this->transport->getRoundTripTime();
	}

	public function getBytesSent() : int{
		return $this->transport->getBytesSent();
	}

	public function getBytesReceived() : int{
		return $this->transport->getBytesReceived();
	}

	public function close() : void{
		try{
			if(!$this->closed){
				$this->closed = true;
				if($this->offeredAt !== null && !$this->established){
					$this->reporter->report(new NegotiationFailure(
						$this->reporter->now() - $this->offeredAt,
						$this->getState(),
						$this->everConnected,
						$this->answered,
						array_keys($this->clientAddresses),
						array_keys($this->serverAddresses),
						array_keys($this->channels)
					));
				}
			}
		}catch(\Throwable){
			//close() must never throw; a report is not worth breaking the connection's cleanup for
		}finally{
			$this->transport->close();
		}
	}

	private function bothChannelsOpen() : bool{
		$reliable = $this->channels[Reliability::RELIABLE->getChannelLabel()] ?? null;
		$unreliable = $this->channels[Reliability::UNRELIABLE->getChannelLabel()] ?? null;
		try{
			return $reliable !== null && $unreliable !== null && $reliable->isOpen() && $unreliable->isOpen();
		}catch(\Throwable){
			return false;
		}
	}

	/**
	 * Adds the address of every candidate in an SDP description, or in a single candidate attribute, that names an
	 * IP address. Anything else (mDNS names, malformed lines) is left out, so that only plain addresses reach the log.
	 *
	 * @phpstan-param array<string, true> $addresses
	 */
	private static function collectAddresses(string $sdpOrCandidate, array &$addresses) : void{
		$found = [];
		if(preg_match_all('/(?:^|\n|a=)candidate:\S+ \d+ \S+ \d+ (\S+) \d{1,5} typ /', $sdpOrCandidate, $matches) > 0){
			$found = $matches[1];
		}elseif(preg_match('/^\S+ \d+ \S+ \d+ (\S+) \d{1,5} typ /', $sdpOrCandidate, $single) === 1){
			$found = [$single[1]];
		}
		foreach($found as $address){
			if(count($addresses) >= self::MAX_ADDRESSES){
				return;
			}
			if(filter_var($address, FILTER_VALIDATE_IP) !== false){
				$addresses[$address] = true;
			}
		}
	}
}
