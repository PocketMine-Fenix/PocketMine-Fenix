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
use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\nbt\tag\Tag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\utils\AssumptionFailedError;
use function array_merge;
use function count;

/**
 * An UpdateBlockPacket whose network ID is looked up for the version it is encoded for, see {@see LegacyBlockUpdates}.
 */
final class LegacyBlockUpdatePacket extends UpdateBlockPacket{
	private int $internalStateId;
	private int $defaultRuntimeId;
	/**
	 * @var Tag[]
	 * @phpstan-var array<string, Tag>
	 */
	private array $fakeStateProperties;

	/**
	 * @param Tag[] $fakeStateProperties see Spawnable::getRenderUpdateBugWorkaroundStateProperties()
	 * @phpstan-param array<string, Tag> $fakeStateProperties
	 */
	public static function fromState(BlockPosition $blockPosition, int $internalStateId, array $fakeStateProperties = []) : self{
		$result = new self();
		$result->blockPosition = $blockPosition;
		$result->internalStateId = $internalStateId;
		$result->fakeStateProperties = $fakeStateProperties;
		$result->blockRuntimeId = $result->defaultRuntimeId = $result->lookupNetworkId(TypeConverter::getInstance());
		return $result;
	}

	private function lookupNetworkId(TypeConverter $typeConverter) : int{
		$blockTranslator = $typeConverter->getBlockTranslator();
		if(count($this->fakeStateProperties) === 0){
			return $blockTranslator->internalIdToNetworkId($this->internalStateId);
		}
		$original = $blockTranslator->internalIdToNetworkStateData($this->internalStateId);
		$fake = new BlockStateData($original->getName(), array_merge($original->getStates(), $this->fakeStateProperties), $original->getVersion());
		return $blockTranslator->getBlockStateDictionary()->lookupStateIdFromData($fake) ?? throw new AssumptionFailedError("Unmapped fake blockstate data: " . $fake->toNbt());
	}

	protected function encodePayload(ByteBufferWriter $out, int $protocolId) : void{
		if($this->blockRuntimeId !== $this->defaultRuntimeId){ //changed by a plugin
			parent::encodePayload($out, $protocolId);
			return;
		}
		$this->blockRuntimeId = $this->lookupNetworkId(TypeConverter::getInstance($protocolId));
		try{
			parent::encodePayload($out, $protocolId);
		}finally{
			$this->blockRuntimeId = $this->defaultRuntimeId;
		}
	}
}
