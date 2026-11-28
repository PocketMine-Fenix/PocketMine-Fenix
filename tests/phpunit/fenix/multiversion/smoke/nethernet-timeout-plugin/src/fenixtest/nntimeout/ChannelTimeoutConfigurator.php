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

namespace fenixtest\nntimeout;

use pocketmine\nethernet\server\ServerConfiguration;
use pocketmine\network\mcpe\nethernet\NetherNetServerConfigurator;

/**
 * Runs on the NetherNet thread: the server configuration with another data channel timeout, everything else kept.
 */
final class ChannelTimeoutConfigurator extends NetherNetServerConfigurator{

	public function __construct(
		private float $channelTimeout
	){}

	public function configure(ServerConfiguration $defaults) : ServerConfiguration{
		$defaults->logger->notice("Data channel timeout: " . $this->channelTimeout . " s");
		return new ServerConfiguration(
			identityProvider: $defaults->identityProvider,
			logger: $defaults->logger,
			identityVerifier: $defaults->identityVerifier,
			transportFactory: $defaults->transportFactory,
			budget: $defaults->budget,
			gatheringTimeout: $defaults->gatheringTimeout,
			channelTimeout: $this->channelTimeout,
			maxRemoteCandidates: $defaults->maxRemoteCandidates,
			maxNegotiations: $defaults->maxNegotiations,
			maxNegotiationsPerAddress: $defaults->maxNegotiationsPerAddress,
			advertisedAddresses: $defaults->advertisedAddresses
		);
	}
}
