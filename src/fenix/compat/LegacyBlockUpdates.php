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

namespace pocketmine\fenix\compat;

use pocketmine\block\tile\Spawnable;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\world\World;
use function count;
use function get_debug_type;

/**
 * PocketMine-MP's World::createBlockUpdatePackets($blocks), which InvMenu calls to restore a block when a menu closes.
 * NetherGames added a TypeConverter in front, so the old call was a TypeError that stopped the server.
 *
 * The old call does not say who receives the packets, so these packets look up everything that differs between
 * versions when they are encoded. They must stay the same as what World::createBlockUpdatePackets() makes.
 *
 * Delete src/fenix/compat/LegacyBlock*.php and the hook in World when upstream accepts the array form again.
 */
final class LegacyBlockUpdates{

	private function __construct(){
		//NOOP
	}

	/**
	 * @param Vector3[] $blocks
	 *
	 * @return ClientboundPacket[]
	 * @phpstan-return list<ClientboundPacket>
	 */
	public static function create(World $world, array $blocks) : array{
		$packets = [];
		foreach($blocks as $pos){
			if(!($pos instanceof Vector3)){
				throw new \TypeError("Expected Vector3 in blocks array, got " . get_debug_type($pos));
			}
			[$x, $y, $z] = [$pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()];
			$block = $world->getBlockAt($x, $y, $z);
			$blockPosition = BlockPosition::fromVector3($pos);

			$tile = $world->getTileAt($x, $y, $z);
			if($tile instanceof Spawnable){
				$expectedClass = $block->getIdInfo()->getTileClass();
				if($expectedClass !== null && $tile instanceof $expectedClass && count($fakeStateProperties = $tile->getRenderUpdateBugWorkaroundStateProperties($block)) > 0){
					$packets[] = LegacyBlockUpdatePacket::fromState($blockPosition, $block->getStateId(), $fakeStateProperties);
				}
			}
			$packets[] = LegacyBlockUpdatePacket::fromState($blockPosition, $block->getStateId());
			if($tile instanceof Spawnable){
				$packets[] = LegacyBlockTilePacket::fromTile($blockPosition, $tile);
			}
		}
		return $packets;
	}
}
