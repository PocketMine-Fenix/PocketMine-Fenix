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

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\tile\Cauldron;
use pocketmine\block\tile\Chest;
use pocketmine\block\tile\FlowerPot;
use pocketmine\block\VanillaBlocks;
use pocketmine\color\Color;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\convert\BlockStateDictionaryEntry;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\UpdateBlockPacket;
use pocketmine\network\mcpe\StandardPacketBroadcaster;
use pocketmine\Server;
use pocketmine\world\format\Chunk;
use pocketmine\world\particle\BlockBreakParticle;
use pocketmine\world\particle\HeartParticle;
use pocketmine\world\sound\BlockBreakSound;
use pocketmine\world\sound\NoteInstrument;
use pocketmine\world\sound\NoteSound;
use pocketmine\world\World;
use function array_map;
use function count;

/**
 * Calls to World, tiles, particles and sounds the way plugins written for PocketMine-MP make them.
 */
final class LegacyEngineCallsTest extends TestCase{

	private static function newWorld() : World{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$set = static function(string $name, mixed $value) use ($world) : void{
			$property = new \ReflectionProperty(World::class, $name);
			$property->setValue($world, $value);
		};
		$set("minY", World::Y_MIN);
		$set("maxY", World::Y_MAX);
		$set("blockStateRegistry", RuntimeBlockStateRegistry::getInstance());

		$chunk = new Chunk([], true);
		$blocks = [
			1 => VanillaBlocks::STONE(),
			2 => VanillaBlocks::CHEST(),
			3 => VanillaBlocks::WATER_CAULDRON(),
			4 => VanillaBlocks::FLOWER_POT(),
		];
		foreach($blocks as $x => $block){
			$chunk->setBlockStateId($x, 64, 0, $block->getStateId());
		}
		$chunk->addTile(new Chest($world, new Vector3(2, 64, 0)));
		$cauldron = new Cauldron($world, new Vector3(3, 64, 0));
		$cauldron->setCustomWaterColor(new Color(1, 2, 3));
		$chunk->addTile($cauldron);
		$flowerPot = new FlowerPot($world, new Vector3(4, 64, 0));
		$flowerPot->setPlant(VanillaBlocks::DANDELION());
		$chunk->addTile($flowerPot);
		$set("chunks", [World::chunkHash(0, 0) => $chunk]);
		return $world;
	}

	/**
	 * InvMenu, when a menu closes: foreach($world->createBlockUpdatePackets([$position]) as $packet) send it.
	 */
	public function testMenuCloseSendsTheRightBlocksToEveryVersion() : void{
		$world = self::newWorld();
		$positions = [new Vector3(1, 64, 0), new Vector3(2, 64, 0), new Vector3(3, 64, 0), new Vector3(4, 64, 0)];

		//the same packets go to every version, as when a plugin sends them to all viewers
		$packets = $world->createBlockUpdatePackets($positions);
		self::assertCount(9, $packets, "stone 1; chest 1 + tile; cauldron and flower pot 1 + tile + the packet that makes the client redraw them");

		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$session = SendOnlySession::create($protocolId);
			foreach($packets as $packet){
				$session->sendDataPacket($packet);
			}
			$expected = array_map(function(ClientboundPacket $packet) use ($protocolId) : string{
				$out = new ByteBufferWriter();
				$packet->encode($out, $protocolId);
				return $out->getData();
			}, $world->createBlockUpdatePackets(TypeConverter::getInstance($protocolId), $positions));
			self::assertSame($expected, SendOnlySession::takeSent($session), "protocol $protocolId");
		}
	}

	/**
	 * What a plugin writes to the packets, before sending or in DataPacketSendEvent, must reach every version.
	 */
	public function testBlockUpdatesChangedByAPlugin() : void{
		[$block, , $tile] = self::newWorld()->createBlockUpdatePackets([new Vector3(1, 64, 0), new Vector3(2, 64, 0)]);
		self::assertInstanceOf(UpdateBlockPacket::class, $block);
		self::assertInstanceOf(BlockActorDataPacket::class, $tile);
		$before = [$block->blockRuntimeId, $tile->nbt];
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$block->encode(new ByteBufferWriter(), $protocolId);
			$tile->encode(new ByteBufferWriter(), $protocolId);
			self::assertSame($before, [$block->blockRuntimeId, $tile->nbt], "nothing is left over from protocol $protocolId");
		}

		$block->blockRuntimeId = 123;
		$tile->nbt = new CacheableNbt(CompoundTag::create()->setString("CustomName", "changed"));
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$session = SendOnlySession::create($protocolId);
			$session->sendDataPacket($block);
			$session->sendDataPacket(UpdateBlockPacket::create($block->blockPosition, 123, $block->flags, $block->dataLayerId));
			$session->sendDataPacket($tile);
			$session->sendDataPacket(BlockActorDataPacket::create($tile->blockPosition, $tile->nbt));
			[$sentBlock, $expectedBlock, $sentTile, $expectedTile] = SendOnlySession::takeSent($session);
			self::assertSame($expectedBlock, $sentBlock, "protocol $protocolId");
			self::assertSame($expectedTile, $sentTile, "protocol $protocolId");
		}
	}

	public function testTheOldCallStillChecksItsArguments() : void{
		$this->expectException(\TypeError::class);
		self::newWorld()->createBlockUpdatePackets(["not a position"]); /** @phpstan-ignore argument.type */
	}

	public function testTileSpawnDataDefaultsToTheNewestVersion() : void{
		$tile = self::newWorld()->getTileAt(2, 64, 0);
		self::assertInstanceOf(Chest::class, $tile);
		self::assertSame($tile->getSerializedSpawnCompound(TypeConverter::getInstance()), $tile->getSerializedSpawnCompound());
	}

	public function testParticlesAndSoundsEncodeWithoutBeingToldTheVersion() : void{
		$pos = new Vector3(1, 2, 3);
		$newestBlockId = fn(Block $block) => TypeConverter::getInstance()->getBlockTranslator()->internalIdToNetworkId($block->getStateId());
		$stone = VanillaBlocks::STONE();

		self::assertCount(1, (new HeartParticle())->encode($pos));
		self::assertCount(1, (new NoteSound(NoteInstrument::PIANO, 1))->encode($pos));
		self::assertSame($newestBlockId($stone), (new BlockBreakParticle($stone))->toRuntimeId());
		self::assertSame($newestBlockId($stone), (new BlockBreakSound($stone))->toRuntimeId());
		self::assertGreaterThan(0, count((new BlockBreakSound($stone))->encode($pos)));
	}

	public function testOldConstructors() : void{
		$entry = new BlockStateDictionaryEntry("minecraft:stone", [], 0);
		self::assertSame("minecraft:stone", $entry->generateStateData()->getName());

		$server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
		self::assertEquals(new StandardPacketBroadcaster($server, ProtocolInfo::CURRENT_PROTOCOL), new StandardPacketBroadcaster($server));
	}
}
