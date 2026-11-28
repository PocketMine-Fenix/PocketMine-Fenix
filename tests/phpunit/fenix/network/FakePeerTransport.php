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

namespace pocketmine\fenix\network;

use pocketmine\nethernet\transport\PeerTransport;
use pocketmine\nethernet\transport\TransportException;
use pocketmine\nethernet\transport\TransportState;
use pocketmine\nethernet\utils\InternetAddress;

final class FakePeerTransport implements PeerTransport{

	public bool $rejectOffer = false;
	public int $closeCalls = 0;
	/**
	 * @var string[]
	 * @phpstan-var list<string>
	 */
	public array $channels = [];
	/** Whether the channels this fake hands out are open. */
	public bool $channelsOpen = false;
	public bool $throwFromGetState = false;
	public bool $throwFromGetReliability = false;
	public ?InternetAddress $remoteAddress = null;

	public function __construct(
		private TransportState $state,
		private NegotiationFailureReporterTest $test
	){}

	public function setRemoteOffer(string $sdp) : void{
		if($this->rejectOffer){
			throw new TransportException("rejected");
		}
	}

	public function getLocalDescription() : string{
		return "v=0\r\n" .
			"a=candidate:1 1 UDP 2114977535 192.168.100.11 61486 typ host\r\n" .
			"a=candidate:2 1 UDP 2114977279 100.81.39.11 61486 typ host\r\n";
	}

	public function isGatheringComplete() : bool{
		return true;
	}

	public function addRemoteCandidate(string $candidate) : void{

	}

	public function pollLocalCandidates() : array{
		return [];
	}

	public function pollChannels() : array{
		$channels = [];
		foreach($this->channels as $label){
			$channels[] = $this->test->createChannel($label, $this->channelsOpen, $this->throwFromGetReliability);
		}
		$this->channels = [];
		return $channels;
	}

	public function getState() : TransportState{
		if($this->throwFromGetState){
			throw new \RuntimeException("extension failure");
		}
		return $this->closeCalls > 0 ? TransportState::CLOSED : $this->state;
	}

	public function hasLostConnectivity() : bool{
		return false;
	}

	public function getRemoteAddress() : ?InternetAddress{
		return $this->remoteAddress;
	}

	public function getRoundTripTime() : ?int{
		return null;
	}

	public function getBytesSent() : int{
		return 0;
	}

	public function getBytesReceived() : int{
		return 0;
	}

	public function close() : void{
		$this->closeCalls++;
	}
}
