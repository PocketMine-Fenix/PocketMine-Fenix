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
use pmmp\webrtc\DataChannel;
use pmmp\webrtc\DataChannelOptions;
use pmmp\webrtc\GatheringState;
use pmmp\webrtc\PeerConnection;
use pmmp\webrtc\PeerConnectionOptions;
use pocketmine\fenix\network\nethernet\NegotiationFailureReporter;
use pocketmine\fenix\network\nethernet\ObservedTransportFactory;
use pocketmine\nethernet\identity\AssertionIdentityVerifier;
use pocketmine\nethernet\identity\SelfSignedIdentityProvider;
use pocketmine\nethernet\identity\ServerIdentity;
use pocketmine\nethernet\negotiation\Negotiation;
use pocketmine\nethernet\negotiation\TransportNegotiator;
use pocketmine\nethernet\protocol\Reliability;
use pocketmine\nethernet\server\ServerConfiguration;
use function extension_loaded;
use function microtime;
use function usleep;

/**
 * Runs NetherNet's own negotiator with real WebRTC peer connections on this machine, the way NetherNetThread sets it
 * up, and checks which outcomes are reported.
 */
final class NegotiationFailureWebRtcTest extends TestCase{

	private CapturingLogger $logger;
	private TransportNegotiator $negotiator;
	private PeerConnection $client;
	private DataChannel $reliable;
	private DataChannel $unreliable;

	protected function setUp() : void{
		if(!extension_loaded("webrtc")){
			self::markTestSkipped("ext-webrtc is not loaded");
		}
		$this->logger = new CapturingLogger();
		$configuration = NegotiationFailureReporter::observe(new ServerConfiguration(
			identityProvider: new SelfSignedIdentityProvider(ServerIdentity::generate()),
			logger: $this->logger,
			identityVerifier: new AssertionIdentityVerifier(allowAnonymous: true)
		), fn() : bool => false);
		self::assertInstanceOf(ObservedTransportFactory::class, $configuration->transportFactory);

		//as NetherNetServer::create() builds it
		$this->negotiator = new TransportNegotiator(
			$configuration->identityProvider,
			$configuration->identityVerifier,
			$configuration->transportFactory,
			$configuration->budget,
			$configuration->gatheringTimeout,
			$configuration->channelTimeout,
			$configuration->maxRemoteCandidates,
			$configuration->maxNegotiations,
			$configuration->maxNegotiationsPerAddress,
			$configuration->logger,
			$configuration->advertisedAddresses
		);

		$this->client = new PeerConnection(PeerConnectionOptions::create()->setIceTcpEnabled(false));
		$this->reliable = $this->client->createDataChannel(Reliability::RELIABLE->getChannelLabel());
		$this->unreliable = $this->client->createDataChannel(Reliability::UNRELIABLE->getChannelLabel(), DataChannelOptions::create()->setUnordered(true)->setMaxRetransmits(0));
	}

	protected function tearDown() : void{
		if(isset($this->client)){
			$this->client->close();
		}
		if(isset($this->negotiator)){
			$this->negotiator->shutdown();
		}
	}

	private function beginNegotiation() : Negotiation{
		$deadline = microtime(true) + 10;
		while($this->client->getGatheringState() !== GatheringState::COMPLETE && microtime(true) < $deadline){
			usleep(5_000);
		}
		$offer = $this->client->getLocalDescription();
		self::assertNotNull($offer, "the client produced no offer");

		$negotiation = $this->negotiator->beginNegotiation($offer, "1234567890", peerAddress: "127.0.0.1");
		while($negotiation->getAnswer() === null && !$negotiation->isFinished() && microtime(true) < $deadline){
			$this->negotiator->tick(microtime(true));
			usleep(5_000);
		}
		self::assertNotNull($negotiation->getAnswer(), "no answer: " . ($negotiation->getFailureReason() ?? "timed out"));
		return $negotiation;
	}

	public function testAJoinThatSucceedsIsNotReported() : void{
		$negotiation = $this->beginNegotiation();
		$answer = $negotiation->getAnswer();
		self::assertNotNull($answer);
		$this->client->setRemoteAnswer($answer);

		$established = [];
		$deadline = microtime(true) + 10;
		while(!$negotiation->isFinished() && microtime(true) < $deadline){
			$this->client->pollDataChannels();
			$this->negotiator->tick(microtime(true));
			usleep(5_000);
		}
		$established = $this->negotiator->takeEstablished();
		self::assertCount(1, $established, "the join did not complete: " . ($negotiation->getFailureReason() ?? "timed out"));
		self::assertTrue($this->reliable->isOpen() && $this->unreliable->isOpen());

		$established[0]->transport->close();
		self::assertSame([], $this->logger->warnings);
	}

	public function testAClientThatNeverConnectsIsReportedOnce() : void{
		$negotiation = $this->beginNegotiation();
		//the client never applies the answer, so the server's checks go unanswered until the data channel deadline
		$now = microtime(true);
		$this->negotiator->tick($now);
		$this->negotiator->tick($now + ServerConfiguration::DEFAULT_CHANNEL_TIMEOUT + 0.1);

		self::assertTrue($negotiation->isFailed());
		self::assertSame("Peer did not open both data channels", $negotiation->getFailureReason());
		self::assertCount(1, $this->logger->warnings);
		self::assertStringContainsString("could not connect: no ICE candidate pair worked, or the DTLS handshake did not finish", $this->logger->warnings[0]);
		//NetherNet adds the signaling peer's address as a candidate, so it is among the client's addresses
		self::assertStringContainsString("127.0.0.1", $this->logger->warnings[0]);
		self::assertStringContainsString("transport.nethernet.advertise-addresses", $this->logger->warnings[0]);
	}
}
