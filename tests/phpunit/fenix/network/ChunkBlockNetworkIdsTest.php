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
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\network\mcpe\ChunkRequestTask;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\BlockTranslator;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\LevelChunkPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\types\ChunkPosition;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\utils\Utils;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\generator\normal\Normal;
use pocketmine\world\generator\PopulationUtils;
use pocketmine\world\World;
use function array_rand;
use function chr;
use function mt_rand;
use function mt_srand;

/**
 * Chunk packets encoded without the version's block table must be exactly the ones ChunkSerializer makes. When this
 * fails after an upstream sync, apply upstream's change to ChunkBlockNetworkIds::serializeFullChunk() as well.
 */
class ChunkBlockNetworkIdsTest extends TestCase{
	private const UNKNOWN_STATE_ID = 123456789;
	private const DIMENSIONS = [DimensionIds::OVERWORLD, DimensionIds::NETHER, DimensionIds::THE_END];

	/**
	 * @var Chunk[]
	 * @phpstan-var array<string, Chunk>|null
	 */
	private static ?array $chunks = null;

	public static function tearDownAfterClass() : void{
		self::$chunks = null;
	}

	/**
	 * @return Chunk[]
	 * @phpstan-return array<string, Chunk>
	 */
	private static function chunks() : array{
		if(self::$chunks !== null){
			return self::$chunks;
		}
		$neighbours = [];
		for($x = -1; $x <= 1; ++$x){
			for($z = -1; $z <= 1; ++$z){
				if($x !== 0 || $z !== 0){
					$neighbours[World::chunkHash($x, $z)] = null;
				}
			}
		}
		[$generated, ] = PopulationUtils::populateChunkWithAdjacents(World::Y_MIN, World::Y_MAX, new Normal(1234, ""), 0, 0, null, $neighbours);
		$compacted = clone $generated;
		$compacted->collectGarbage();

		$states = [];
		foreach(RuntimeBlockStateRegistry::getInstance()->getAllKnownStates() as $state){
			$states[] = $state->getStateId();
		}
		mt_srand(7);
		$random = new Chunk([], true);
		for($i = 0; $i < 12000; ++$i){
			$random->setBlockStateId(mt_rand(0, 15), mt_rand(-64, 319), mt_rand(0, 15), $states[array_rand($states)]);
		}
		mt_srand();

		$unknown = new Chunk([], true);
		$unknown->setBlockStateId(1, 1, 1, self::UNKNOWN_STATE_ID);

		//a second layer, a layer of one block (no palette size is written then), and empty subchunks in between
		$layered = new Chunk([], true);
		$water = new PalettedBlockArray(VanillaBlocks::AIR()->getStateId());
		$water->set(3, 3, 3, VanillaBlocks::WATER()->getStateId());
		$layered->setSubChunk(2, new SubChunk(VanillaBlocks::AIR()->getStateId(), [new PalettedBlockArray(VanillaBlocks::STONE()->getStateId()), $water], new PalettedBlockArray(1)));
		$layered->setBiomeId(0, 5, 0, 300); //not a biome that exists

		return self::$chunks = [
			"generated" => $generated,
			"generated, compacted" => $compacted,
			"random blocks" => $random,
			"unknown block" => $unknown,
			"two layers" => $layered,
			"empty" => new Chunk([], true),
		];
	}

	/**
	 * @return int[][]
	 * @phpstan-return iterable<string, array{int}>
	 */
	public static function protocols() : iterable{
		foreach(KnownProtocols::all() as $protocol){
			yield "protocol $protocol" => [$protocol];
		}
	}

	/**
	 * @dataProvider protocols
	 */
	public function testSameBytesAsChunkSerializer(int $protocol) : void{
		$converter = TypeConverter::getInstance($protocol);
		foreach(Utils::stringifyKeys(self::chunks()) as $name => $chunk){
			$networkIds = ChunkBlockNetworkIds::collect($chunk, $converter->getBlockTranslator());
			//the worker gets a serialized copy
			$copy = FastChunkSerializer::deserializeTerrain(FastChunkSerializer::serializeTerrain($chunk));
			foreach(self::DIMENSIONS as $dimension){
				self::assertTrue(
					ChunkSerializer::serializeFullChunk($copy, $dimension, $converter, "tiles") === ChunkBlockNetworkIds::serializeFullChunk($copy, $dimension, $networkIds, $protocol, "tiles"),
					"$name, dimension $dimension"
				);
			}
		}
	}

	private static function expectedPacket(Chunk $chunk, TypeConverter $converter) : string{
		$protocol = $converter->getProtocolId();
		$stream = new ByteBufferWriter();
		PacketBatch::encodePackets($stream, $protocol, [LevelChunkPacket::create(
			new ChunkPosition(5, -6),
			DimensionIds::OVERWORLD,
			ChunkSerializer::getSubChunkCount($chunk, DimensionIds::OVERWORLD),
			null,
			false,
			[],
			ChunkSerializer::serializeFullChunk($chunk, DimensionIds::OVERWORLD, $converter),
			false
		)]);
		$compressor = ZlibCompressor::getInstance();
		return ($protocol >= ProtocolInfo::PROTOCOL_1_20_60 ? chr($compressor->getNetworkType()->value) : "") . $compressor->compress($stream->getData());
	}

	public function testTheWorkerLoadsNoBlockTable() : void{
		$chunk = self::chunks()["generated"];
		$converter = TypeConverter::getInstance(ProtocolInfo::PROTOCOL_1_20_80);
		$expected = self::expectedPacket($chunk, $converter);
		$task = new ChunkRequestTask(5, -6, DimensionIds::OVERWORLD, $chunk, $converter, new CompressBatchPromise(), ZlibCompressor::getInstance());

		$converters = TypeConverter::getAll();
		$tables = new \ReflectionProperty(BlockTranslator::class, "loaded");
		$loadedTables = $tables->getValue();
		TypeConverter::reset();
		$tables->setValue(null, []);
		try{
			$task->onRun(); //as in a new worker: nothing is loaded yet
			self::assertSame([], TypeConverter::getAll());
			self::assertSame([], $tables->getValue());
		}finally{
			$tables->setValue(null, $loadedTables);
			foreach($converters as $protocol => $instance){
				TypeConverter::setInstance($instance, $protocol);
			}
		}
		self::assertTrue($expected === $task->getResult());
	}

	public function testSubclassThatPutsOtherBlocksIntoTheChunk() : void{
		$converter = TypeConverter::getInstance(ProtocolInfo::PROTOCOL_1_20_80);
		$task = new BlockHidingChunkRequestTask(5, -6, DimensionIds::OVERWORLD, new Chunk([], true), $converter, new CompressBatchPromise(), ZlibCompressor::getInstance());
		$task->onRun();
		self::assertTrue(self::expectedPacket(BlockHidingChunkRequestTask::replacement(), $converter) === $task->getResult());
	}
}

/** Like the anti-xray plugins: changes the chunk in the worker, then lets the parent encode it. */
class BlockHidingChunkRequestTask extends ChunkRequestTask{
	public static function replacement() : Chunk{
		$chunk = new Chunk([], true);
		$chunk->setBlockStateId(0, 10, 0, VanillaBlocks::DIAMOND_ORE()->getStateId());
		return $chunk;
	}

	public function onRun() : void{
		$this->chunk = FastChunkSerializer::serializeTerrain(self::replacement());
		parent::onRun();
	}
}
