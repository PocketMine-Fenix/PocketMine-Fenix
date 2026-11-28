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
use pocketmine\fenix\network\nethernet\ObservedTransportFactory;
use pocketmine\nethernet\identity\AssertionIdentityVerifier;
use pocketmine\nethernet\identity\SelfSignedIdentityProvider;
use pocketmine\nethernet\identity\ServerIdentity;
use pocketmine\nethernet\protocol\Reliability;
use pocketmine\nethernet\server\ServerConfiguration;
use pocketmine\nethernet\transport\ConnectionBudgetConfiguration;
use pocketmine\nethernet\transport\MessageChannel;
use pocketmine\nethernet\transport\TransportException;
use pocketmine\nethernet\transport\TransportState;
use pocketmine\nethernet\utils\InternetAddress;
use function count;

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
		self::assertStringContainsString("a join (offered candidates: fd7a:115c:a1e0::e936:270c, 192.168.100.11, 100.81.39.11) did not complete", $warning);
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
		$inner->channelsOpen = true;
		$inner->remoteAddress = new InternetAddress("192.168.100.11", 50417, 4);
		self::assertCount(2, $transport->pollChannels());
		self::assertNotNull($transport->getRemoteAddress()); //NetherNet takes the connection over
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
		self::assertStringContainsString("(offered candidates: 198.51.100.1, 198.51.100.2, 198.51.100.3, 198.51.100.4, 198.51.100.5, 198.51.100.6, 198.51.100.7, 198.51.100.8) did not complete", $this->logger->warnings[0]);
	}

	public function testTrickledCandidatesAreCollected() : void{
		$inner = new FakePeerTransport(TransportState::CONNECTING, $this);
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		$transport->setRemoteOffer("v=0\r\n");
		$transport->addRemoteCandidate("candidate:1 1 udp 1694498815 127.0.0.1 50000 typ srflx raddr 0.0.0.0 rport 0");
		$transport->addRemoteCandidate("1 1 udp 2114977535 192.168.100.11 50000 typ host");
		$transport->close();

		self::assertCount(1, $this->logger->warnings);
		self::assertStringContainsString("(offered candidates: 127.0.0.1, 192.168.100.11) did not complete", $this->logger->warnings[0]);
		self::assertStringContainsString("closed before the server had prepared its answer", $this->logger->warnings[0]);
		self::assertStringNotContainsString("STUN", $this->logger->warnings[0], "a close right after the offer is not a gathering problem");
	}

	public function testBothChannelsAnnouncedButNotOpenIsAFailure() : void{
		//NetherNet's "Peer did not open both data channels": the channels exist, but never open
		$inner = new FakePeerTransport(TransportState::CONNECTED, $this);
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		$transport->setRemoteOffer(self::OFFER);
		$transport->getLocalDescription();
		$transport->getState();
		$inner->channels = [Reliability::RELIABLE->getChannelLabel(), Reliability::UNRELIABLE->getChannelLabel()];
		self::assertCount(2, $transport->pollChannels());
		$this->now += 5.0;
		$transport->close();

		self::assertCount(1, $this->logger->warnings);
		self::assertStringContainsString("the client announced both data channels, but they did not open (after 5.0 s)", $this->logger->warnings[0]);
	}

	public function testAFailingExtensionCallDoesNotLoseChannelsOrSkipTheClose() : void{
		$inner = new FakePeerTransport(TransportState::CONNECTED, $this);
		$inner->throwFromGetReliability = true;
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		$transport->setRemoteOffer(self::OFFER);
		$inner->channels = [Reliability::RELIABLE->getChannelLabel(), Reliability::UNRELIABLE->getChannelLabel()];
		self::assertCount(2, $transport->pollChannels(), "drained channels are still handed to NetherNet");

		$inner->throwFromGetState = true;
		$transport->close();
		self::assertSame(1, $inner->closeCalls, "the real connection is closed even if reading its state fails");
	}

	public function testAQuickCloseWithoutAnAnswerDoesNotBlameStun() : void{
		$inner = new FakePeerTransport(TransportState::CONNECTING, $this);
		$transport = new ObservedPeerTransport($inner, $this->reporter());
		$transport->setRemoteOffer(self::OFFER);
		$this->now += 0.2;
		$transport->close();
		self::assertStringContainsString("closed before the server had prepared its answer (after 0.2 s)", $this->logger->warnings[0]);

		$slow = new ObservedPeerTransport(new FakePeerTransport(TransportState::CONNECTING, $this), $this->reporter());
		$slow->setRemoteOffer("a=candidate:1 1 UDP 1 10.0.0.9 50000 typ host\r\n");
		$this->now += 15.0;
		$slow->close();
		self::assertStringContainsString("unreachable STUN/TURN servers delay the answer", $this->logger->warnings[1]);
	}

	public function testObserveCopiesEveryConfigurationSetting() : void{
		$defaults = new ServerConfiguration(
			identityProvider: new SelfSignedIdentityProvider(ServerIdentity::generate()),
			logger: $this->logger
		);
		//a value different from the default for every setting this NetherNet version has
		$configuration = new ServerConfiguration(
			identityProvider: $defaults->identityProvider,
			logger: $this->logger,
			identityVerifier: new AssertionIdentityVerifier(allowAnonymous: true),
			transportFactory: $defaults->transportFactory,
			budget: new ConnectionBudgetConfiguration(),
			gatheringTimeout: 7.5,
			channelTimeout: 12.5,
			maxRemoteCandidates: 7,
			maxNegotiations: 9,
			maxNegotiationsPerAddress: 3,
			advertisedAddresses: ["203.0.113.10"]
		);
		$observed = NegotiationFailureReporter::observe($configuration, fn() : bool => false);

		$parameters = (new \ReflectionMethod(ServerConfiguration::class, "__construct"))->getParameters();
		self::assertGreaterThanOrEqual(11, count($parameters));
		foreach($parameters as $parameter){
			$name = $parameter->getName();
			$property = new \ReflectionProperty(ServerConfiguration::class, $name);
			self::assertTrue($property->isPublic(), "observe() reads every constructor parameter from the public property $name");
			if($name === "transportFactory"){
				self::assertInstanceOf(ObservedTransportFactory::class, $observed->transportFactory);
			}else{
				self::assertSame($property->getValue($configuration), $property->getValue($observed), "observe() keeps $name");
			}
		}
	}

	public function createChannel(string $label, bool $open = false, bool $throwFromGetReliability = false) : MessageChannel{
		$channel = $this->createMock(MessageChannel::class);
		$channel->method("getLabel")->willReturn($label);
		if($throwFromGetReliability){
			$channel->method("getReliability")->willThrowException(new \RuntimeException("extension failure"));
		}else{
			$channel->method("getReliability")->willReturn(Reliability::fromChannelLabel($label));
		}
		$channel->method("isOpen")->willReturn($open);
		return $channel;
	}
}
