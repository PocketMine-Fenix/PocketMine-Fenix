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

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\network\nethernet\NegotiationFailureReporter;
use pocketmine\fenix\network\nethernet\ObservedPeerTransport;
use pocketmine\nethernet\protocol\Reliability;
use pocketmine\nethernet\transport\MessageChannel;
use pocketmine\nethernet\transport\TransportException;
use pocketmine\nethernet\transport\TransportState;

final class NegotiationFailureReporterTest extends TestCase{

	private const OFFER = "v=0\r\n" .
		"a=candidate:1 1 UDP 2116026367 fd7a:115c:a1e0::e936:270c 50417 typ host\r\n" .
		"a=candidate:2 1 UDP 2114977535 192.168.100.11 50417 typ host\r\n" .
		"a=candidate:3 1 UDP 2114977279 abcdef12-3456.local 50417 typ host\r\n" .
		"a=candidate:4 1 UDP 2114977279 100.81.39.11 50417 typ host\r\n";

	private float $now = 1000.0;
	private CapturingLogger $logger;
	private bool $stopping = false;

	protected function setUp() : void{
		$this->logger = new CapturingLogger();
	}

	/**
	 * @param string[]|null $advertised
	 * @phpstan-param list<string>|null $advertised
	 */
	private function reporter(?array $advertised = null) : NegotiationFailureReporter{
		return new NegotiationFailureReporter($this->logger, $advertised, fn() : bool => $this->stopping, fn() : float => $this->now);
	}

	/**
	 * Runs a connection that gets the offer and answer through, then times out after 5 seconds.
	 *
	 * @param string[] $channels labels the client opens
	 * @phpstan-param list<string> $channels
	 */
	private function failedConnection(NegotiationFailureReporter $reporter, string $offer = self::OFFER, array $channels = [], TransportState $state = TransportState::CONNECTING) : void{
		$inner = new FakePeerTransport($state, $this);
		$transport = new ObservedPeerTransport($inner, $reporter);
		$transport->setRemoteOffer($offer);
		$transport->getLocalDescription();
		foreach($channels as $label){
			$inner->channels[] = $label;
		}
		$transport->pollChannels();
		$transport->getState();
		$this->now += 5.0;
		$transport->close();
		$transport->close(); //NetherNet closes a failed connection twice
		self::assertSame(2, $inner->closeCalls);
	}

	public function testAFailedConnectionIsAWarningWithTheAdvertiseAddressesHint() : void{
		$this->failedConnection($this->reporter());

		self::assertSame([], $this->logger->debug);
		self::assertCount(1, $this->logger->warnings);
		$warning = $this->logger->warnings[0];
		self::assertStringContainsString("A client at fd7a:115c:a1e0::e936:270c, 192.168.100.11, 100.81.39.11 could not connect", $warning);
		self::assertStringContainsString("no ICE candidate pair worked, or the DTLS handshake did not finish (after 5.0 s)", $warning);
		self::assertStringContainsString("this server offered 192.168.100.11, 100.81.39.11", $warning);
		self::assertStringContainsString("transport.nethernet.advertise-addresses", $warning);
		self::assertStringNotContainsString(".local", $warning, "only IP addresses from the offer are printed");
	}

	public function testTheStageTheConnectionReachedIsNamed() : void{
		$reporter = $this->reporter();
		$offers = [];
		for($i = 1; $i <= 4; $i++){
			$offers[] = "a=candidate:1 1 UDP 1 10.0.0.$i 50000 typ host\r\n";
		}
		$this->failedConnection($reporter, $offers[0], [], TransportState::CONNECTED);
		$this->failedConnection($reporter, $offers[1], [Reliability::RELIABLE->getChannelLabel()], TransportState::CONNECTED);
		$this->failedConnection($reporter, $offers[2], [], TransportState::FAILED);
		$this->failedConnection($reporter, $offers[3], [], TransportState::CLOSED);

		self::assertCount(4, $this->logger->warnings);
		self::assertStringContainsString("the peer connection was made, but the client opened no data channel", $this->logger->warnings[0]);
		self::assertStringContainsString("the client opened only the ReliableDataChannel", $this->logger->warnings[1]);
		self::assertStringContainsString("the peer connection failed", $this->logger->warnings[2]);
		self::assertStringContainsString("the client closed the connection before it was established", $this->logger->warnings[3]);
	}

	public function testTheHintNamesTheConfiguredAdvertiseAddresses() : void{
		$this->failedConnection($this->reporter(["203.0.113.10"]));

		self::assertCount(1, $this->logger->warnings);
		self::assertStringContainsString("transport.nethernet.advertise-addresses is set to 203.0.113.10; make sure clients can reach that address over UDP", $this->logger->warnings[0]);
	}

	public function testAnEstablishedConnectionThatEndsLaterIsNotAFailure() : void{
		$inner = new FakePeerTransport(TransportState::CONNECTED, $this);
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		$transport->setRemoteOffer(self::OFFER);
		$transport->getLocalDescription();
		$inner->channels = [Reliability::RELIABLE->getChannelLabel(), Reliability::UNRELIABLE->getChannelLabel()];
		self::assertCount(2, $transport->pollChannels());
		$this->now += 600.0;
		$transport->close();

		self::assertSame([], $this->logger->warnings);
		self::assertSame([], $this->logger->debug);
	}

	public function testARejectedOfferIsNotReported() : void{
		$inner = new FakePeerTransport(TransportState::CONNECTING, $this);
		$inner->rejectOffer = true;
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		try{
			$transport->setRemoteOffer(self::OFFER);
			self::fail("the offer should have been rejected");
		}catch(TransportException){
			//expected: NetherNet refuses the offer itself and answers the client with an error code
		}
		$transport->close();

		self::assertSame([], $this->logger->warnings);
		self::assertSame([], $this->logger->debug);
	}

	public function testConnectionsClosedByAShutdownAreNotReported() : void{
		$reporter = $this->reporter();
		$this->stopping = true;
		$this->failedConnection($reporter);

		self::assertSame([], $this->logger->warnings);
		self::assertSame([], $this->logger->debug);
	}

	public function testEachClientIsWarnedAboutOnlyOncePerInterval() : void{
		$reporter = $this->reporter();
		$this->failedConnection($reporter);
		$this->failedConnection($reporter);
		$this->failedConnection($reporter);

		self::assertCount(1, $this->logger->warnings);
		self::assertCount(2, $this->logger->debug, "repeated failures stay visible at debug level");

		$this->now += NegotiationFailureReporter::CLIENT_INTERVAL;
		$this->failedConnection($reporter);
		self::assertCount(2, $this->logger->warnings);
		self::assertStringContainsString("2 more failed connection(s) since the last warning were only logged at debug level", $this->logger->warnings[1]);
	}

	public function testWarningsAreCappedAcrossClients() : void{
		$reporter = $this->reporter();
		$clients = NegotiationFailureReporter::WARNING_LIMIT + 20;
		for($i = 0; $i < $clients; $i++){
			$this->failedConnection($reporter, "a=candidate:1 1 UDP 1 198.51.100." . ($i + 1) . " 50000 typ host\r\n");
		}

		self::assertCount(NegotiationFailureReporter::WARNING_LIMIT, $this->logger->warnings);
		self::assertCount(20, $this->logger->debug);
	}

	public function testOnlyAFewAddressesOfAnOfferArePrinted() : void{
		$offer = "";
		for($i = 1; $i <= 40; $i++){
			$offer .= "a=candidate:$i 1 UDP 1 198.51.100.$i 50000 typ host\r\n";
		}
		$this->failedConnection($this->reporter(), $offer);

		self::assertCount(1, $this->logger->warnings);
		self::assertStringContainsString("A client at 198.51.100.1, 198.51.100.2, 198.51.100.3, 198.51.100.4, 198.51.100.5, 198.51.100.6, 198.51.100.7, 198.51.100.8 could not connect", $this->logger->warnings[0]);
	}

	public function testTrickledCandidatesAreCollected() : void{
		$inner = new FakePeerTransport(TransportState::CONNECTING, $this);
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		$transport->setRemoteOffer("v=0\r\n");
		$transport->addRemoteCandidate("candidate:1 1 udp 1694498815 127.0.0.1 50000 typ srflx raddr 0.0.0.0 rport 0");
		$transport->addRemoteCandidate("1 1 udp 2114977535 192.168.100.11 50000 typ host");
		$transport->close();

		self::assertCount(1, $this->logger->warnings);
		self::assertStringContainsString("A client at 127.0.0.1, 192.168.100.11 could not connect", $this->logger->warnings[0]);
	}

	public function createChannel(string $label) : MessageChannel{
		$channel = $this->createMock(MessageChannel::class);
		$channel->method("getLabel")->willReturn($label);
		$channel->method("getReliability")->willReturn(Reliability::fromChannelLabel($label));
		return $channel;
	}
}
