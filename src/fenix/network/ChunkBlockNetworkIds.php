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

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\convert\BlockTranslator;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\world\format\Chunk;
use function count;
use function igbinary_serialize;
use function igbinary_unserialize;

/**
 * Lets the async workers encode chunk packets without the block table of the client's version (5-9 MB per version and
 * worker: with players of all versions online the workers ran out of memory and the server stopped). The main thread
 * has the table anyway, so it looks up the few blocks the chunk contains and sends only those along.
 *
 * serializeFullChunk() is ChunkSerializer::serializeFullChunk() with that small map instead of a TypeConverter, and must
 * produce the same bytes: ChunkBlockNetworkIdsTest fails when upstream changes the format.
 *
 * Can be deleted when upstream's ChunkRequestTask no longer calls TypeConverter::getInstance() in onRun().
 */
final class ChunkBlockNetworkIds{
	private function __construct(){
		//NOOP
	}

	/**
	 * Main thread: the network ID of every block state in the chunk's palettes, serialized for the worker.
	 */
	public static function collect(Chunk $chunk, BlockTranslator $blockTranslator) : string{
		$networkIds = [];
		foreach($chunk->getSubChunks() as $subChunk){
			foreach($subChunk->getBlockLayers() as $blocks){
				foreach($blocks->getPalette() as $stateId){
					$networkIds[$stateId] ??= $blockTranslator->internalIdToNetworkId($stateId);
				}
			}
		}
		return igbinary_serialize($networkIds) ?? throw new AssumptionFailedError("igbinary_serialize() returned null");
	}

	/**
	 * Worker: the payload of the chunk packet.
	 *
	 * @param string $serializedNetworkIds result of collect() for the same chunk
	 * @phpstan-param DimensionIds::* $dimensionId
	 */
	public static function serializeFullChunk(Chunk $chunk, int $dimensionId, string $serializedNetworkIds, int $protocolId, string $tiles) : string{
		/**
		 * @var int[] $networkIds
		 * @phpstan-var array<int, int> $networkIds
		 */
		$networkIds = igbinary_unserialize($serializedNetworkIds);

		$stream = new ByteBufferWriter();
		$subChunkCount = ChunkSerializer::getSubChunkCount($chunk, $dimensionId);
		[$minSubChunkIndex, ] = ChunkSerializer::getDimensionChunkBounds($dimensionId);
		for($y = $minSubChunkIndex; $y < $minSubChunkIndex + $subChunkCount; ++$y){
			$layers = $chunk->getSubChunk($y)->getBlockLayers();
			Byte::writeUnsigned($stream, 8); //version
			Byte::writeUnsigned($stream, count($layers));
			foreach($layers as $blocks){
				$bitsPerBlock = $blocks->getBitsPerBlock();
				$palette = $blocks->getPalette();
				Byte::writeUnsigned($stream, ($bitsPerBlock << 1) | 1);
				$stream->writeByteArray($blocks->getWordArray());
				if($bitsPerBlock !== 0){
					VarInt::writeSignedInt($stream, count($palette));
				}
				foreach($palette as $stateId){
					//the table is only needed if a plugin's subclass of ChunkRequestTask put other blocks into the chunk
					VarInt::writeSignedInt($stream, $networkIds[$stateId] ??= TypeConverter::getInstance($protocolId)->getBlockTranslator()->internalIdToNetworkId($stateId));
				}
			}
		}
		ChunkSerializer::serializeBiomes($chunk, $dimensionId, $stream);
		ChunkSerializer::serializeBorderBlocks($stream);
		$stream->writeByteArray($tiles);

		return $stream->getData();
	}
}
