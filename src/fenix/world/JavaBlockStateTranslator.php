<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\fenix\world;

use pocketmine\block\Block;
use pocketmine\data\bedrock\block\BlockStateData;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function str_starts_with;

/**
 * PocketMine-Fenix (experimental): maps Java Edition block names to PocketMine block state ids.
 *
 * Only the block name is used, without block properties, and only when Java and Bedrock use the same name for a
 * block without state. Everything else becomes air. A full Java-to-Bedrock mapping is future work.
 */
final class JavaBlockStateTranslator{
	/** @var array<string, int> */
	private array $cache = [];

	public int $resolved = 0;
	public int $fallbacks = 0;

	public function translate(string $javaName) : int{
		$name = str_starts_with($javaName, "minecraft:") ? $javaName : "minecraft:" . $javaName;
		if(isset($this->cache[$name])){
			return $this->cache[$name];
		}
		try{
			$stateId = GlobalBlockStateHandlers::getDeserializer()->deserializeBlock(new BlockStateData($name, [], BlockStateData::CURRENT_VERSION))->getStateId();
			$this->resolved++;
		}catch(BlockStateDeserializeException){
			$stateId = Block::EMPTY_STATE_ID; //air
			$this->fallbacks++;
		}
		return $this->cache[$name] = $stateId;
	}
}
