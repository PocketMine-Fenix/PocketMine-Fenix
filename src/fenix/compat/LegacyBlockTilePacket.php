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

use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\tile\Spawnable;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;

/**
 * A BlockActorDataPacket whose NBT is made for the version it is encoded for, see {@see LegacyBlockUpdates}.
 */
final class LegacyBlockTilePacket extends BlockActorDataPacket{
	private Spawnable $tile;

	public static function fromTile(BlockPosition $blockPosition, Spawnable $tile) : self{
		$result = new self;
		$result->blockPosition = $blockPosition;
		$result->tile = $tile;
		$result->nbt = $tile->getSerializedSpawnCompound(TypeConverter::getInstance());
		return $result;
	}

	protected function encodePayload(ByteBufferWriter $out, int $protocolId) : void{
		$this->nbt = $this->tile->getSerializedSpawnCompound(TypeConverter::getInstance($protocolId));
		parent::encodePayload($out, $protocolId);
	}
}
