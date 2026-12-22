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
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;

/**
 * A BlockActorDataPacket whose NBT is made for the version it is encoded for, see {@see LegacyBlockUpdates}.
 */
final class LegacyBlockTilePacket extends BlockActorDataPacket{
	private Spawnable $tile;
	/** @phpstan-var CacheableNbt<CompoundTag> */
	private CacheableNbt $defaultNbt;

	public static function fromTile(BlockPosition $blockPosition, Spawnable $tile) : self{
		$result = new self();
		$result->blockPosition = $blockPosition;
		$result->tile = $tile;
		$result->nbt = $result->defaultNbt = $tile->getSerializedSpawnCompound(TypeConverter::getInstance());
		return $result;
	}

	protected function encodePayload(ByteBufferWriter $out, int $protocolId) : void{
		if($this->nbt !== $this->defaultNbt){ //changed by a plugin
			parent::encodePayload($out, $protocolId);
			return;
		}
		$this->nbt = $this->tile->getSerializedSpawnCompound(TypeConverter::getInstance($protocolId));
		try{
			parent::encodePayload($out, $protocolId);
		}finally{
			$this->nbt = $this->defaultNbt;
		}
	}
}
