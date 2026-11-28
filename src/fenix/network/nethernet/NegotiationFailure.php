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

use pocketmine\nethernet\transport\TransportState;

/**
 * What a NetherNet peer connection that closed before both data channels were handed over had got to.
 */
final class NegotiationFailure{

	/**
	 * @param string[] $clientAddresses addresses of the client's ICE candidates
	 * @param string[] $serverAddresses addresses of the ICE candidates this server gathered
	 * @param string[] $channels        labels of the data channels the client opened
	 * @phpstan-param list<string> $clientAddresses
	 * @phpstan-param list<string> $serverAddresses
	 * @phpstan-param list<string> $channels
	 */
	public function __construct(
		public readonly float $seconds,
		public readonly TransportState $state,
		public readonly bool $everConnected,
		public readonly bool $answered,
		public readonly array $clientAddresses,
		public readonly array $serverAddresses,
		public readonly array $channels
	){}
}
