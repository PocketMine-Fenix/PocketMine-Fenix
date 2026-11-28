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

use pocketmine\nethernet\transport\ConnectionBudgetConfiguration;
use pocketmine\nethernet\transport\PeerTransport;
use pocketmine\nethernet\transport\PeerTransportFactory;

/**
 * @see NegotiationFailureReporter::observe()
 */
final class ObservedTransportFactory implements PeerTransportFactory{

	public function __construct(
		private readonly PeerTransportFactory $factory,
		private readonly NegotiationFailureReporter $reporter
	){}

	public function create(ConnectionBudgetConfiguration $budget) : PeerTransport{
		return new ObservedPeerTransport($this->factory->create($budget), $this->reporter);
	}
}
