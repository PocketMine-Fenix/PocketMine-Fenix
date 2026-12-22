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
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\event\HandlerListManager;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\PlayerListPacket;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\SetScorePacket;
use pocketmine\network\mcpe\protocol\types\ActorEvent;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\network\mcpe\protocol\types\ParticleIds;
use pocketmine\network\mcpe\protocol\types\PlayerListEntry;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntry;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntryAction;
use pocketmine\network\mcpe\protocol\types\skin\SkinData;
use pocketmine\network\mcpe\protocol\types\skin\SkinImage;
use pocketmine\plugin\Plugin;
use Ramsey\Uuid\Uuid;
use function count;
use function str_repeat;

/**
 * Packets built with the calls that plugins written for PocketMine-MP API 5 make. Each one is sent through
 * DataPacketSendEvent to every version and must arrive exactly like the same packet built with the current calls.
 */
final class LegacyPacketCallsTest extends TestCase{
	private Plugin $plugin;

	protected function setUp() : void{
		$this->plugin = self::createStub(Plugin::class);
	}

	protected function tearDown() : void{
		HandlerListManager::global()->unregisterAll($this->plugin);
	}

	/**
	 * @phpstan-param \Closure() : (ClientboundPacket&DataPacket) $old
	 * @phpstan-param \Closure() : (ClientboundPacket&DataPacket) $current
	 */
	private function assertSameForEveryVersion(\Closure $old, \Closure $current) : void{
		$seen = 0;
		SendOnlySession::listen($this->plugin, function(DataPacketSendEvent $event) use (&$seen) : void{
			$seen += count($event->getPackets());
		});
		$oldPacket = $old(); //one packet for all versions, as in a broadcast
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$session = SendOnlySession::create($protocolId);
			$session->sendDataPacket($oldPacket);
			$session->sendDataPacket($current());
			[$actual, $expected] = SendOnlySession::takeSent($session);
			self::assertTrue($expected === $actual, "protocol $protocolId");

			$decoded = clone $oldPacket;
			$in = new ByteBufferReader($actual);
			$decoded->decode($in, $protocolId);
			self::assertSame(0, $in->getUnreadLength(), "protocol $protocolId");
		}
		self::assertSame(2 * count(ProtocolInfo::ACCEPTED_PROTOCOL), $seen, "every packet goes through the event");
	}

	/**
	 * @return ScorePacketEntry[]
	 * @phpstan-return list<ScorePacketEntry>
	 */
	private static function scoreEntries(?int $type, ScorePacketEntryAction ...$actions) : array{
		$entries = [];
		foreach([1, 2] as $line){
			$entry = new ScorePacketEntry();
			$entry->objectiveName = "objective";
			$entry->score = $line;
			$entry->scoreboardId = $line;
			if($type !== null){
				$entry->type = $type;
			}
			foreach($actions as $action){
				$entry->action = $action;
			}
			if($type === ScorePacketEntry::TYPE_FAKE_PLAYER || $actions === [ScorePacketEntryAction::CHANGE_FAKE_PLAYER]){
				$entry->customName = "line $line";
			}else{
				$entry->actorUniqueId = $line;
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	/** ScoreFactory::setScoreLine() and ScoreHud */
	public function testScoreboardLines() : void{
		$this->assertSameForEveryVersion(function() : SetScorePacket{
			$packet = new SetScorePacket();
			$packet->type = SetScorePacket::TYPE_CHANGE;
			foreach(self::scoreEntries(ScorePacketEntry::TYPE_FAKE_PLAYER) as $entry){
				$packet->entries[] = $entry;
			}
			return $packet;
		}, fn() => SetScorePacket::create(self::scoreEntries(null, ScorePacketEntryAction::CHANGE_FAKE_PLAYER)));
	}

	/** ScoreFactory::removeScoreLine(): the entry that was added before is sent again with TYPE_REMOVE */
	public function testScoreboardLineIsRemoved() : void{
		$entries = self::scoreEntries(ScorePacketEntry::TYPE_FAKE_PLAYER);
		SetScorePacket::create(SetScorePacket::TYPE_CHANGE, $entries)->encode(new ByteBufferWriter());

		$this->assertSameForEveryVersion(function() use ($entries) : SetScorePacket{
			$packet = new SetScorePacket();
			$packet->type = SetScorePacket::TYPE_REMOVE;
			$packet->entries = $entries;
			return $packet;
		}, fn() => SetScorePacket::create(self::scoreEntries(null, ScorePacketEntryAction::REMOVE)));
	}

	/** @phpstan-return \Generator<string, array{int, ScorePacketEntryAction}, void, void> */
	public static function scoreEntryTypeProvider() : \Generator{
		yield "player" => [ScorePacketEntry::TYPE_PLAYER, ScorePacketEntryAction::CHANGE_PLAYER];
		yield "entity" => [ScorePacketEntry::TYPE_ENTITY, ScorePacketEntryAction::CHANGE_ENTITY];
		yield "fake player" => [ScorePacketEntry::TYPE_FAKE_PLAYER, ScorePacketEntryAction::CHANGE_FAKE_PLAYER];
	}

	/** @dataProvider scoreEntryTypeProvider */
	public function testSetScoreCreateWithType(int $type, ScorePacketEntryAction $action) : void{
		$this->assertSameForEveryVersion(
			fn() => SetScorePacket::create(SetScorePacket::TYPE_CHANGE, self::scoreEntries($type)),
			fn() => SetScorePacket::create(self::scoreEntries(null, $action))
		);
	}

	/** A plugin for both APIs, or a listener that changes the action of an old packet */
	public function testScoreEntriesWithTheCurrentActionInAnOldPacket() : void{
		$this->assertSameForEveryVersion(
			fn() => SetScorePacket::create(SetScorePacket::TYPE_CHANGE, self::scoreEntries(null, ScorePacketEntryAction::CHANGE_FAKE_PLAYER)),
			fn() => SetScorePacket::create(self::scoreEntries(null, ScorePacketEntryAction::CHANGE_FAKE_PLAYER))
		);
	}

	public function testListenersSeeTheActionOfOldScoreEntries() : void{
		$packet = SetScorePacket::create(SetScorePacket::TYPE_REMOVE, self::scoreEntries(null));
		self::assertSame(ScorePacketEntryAction::REMOVE, $packet->getEntries()[0]->action);
	}

	private static function skin() : SkinData{
		return new SkinData("id", "", "{}", new SkinImage(64, 64, str_repeat("\x00", 64 * 64 * 4)));
	}

	/** Slapper, MiniBosses, VanishV2 */
	public function testPlayerListAdd() : void{
		$uuid = Uuid::fromString("00000000-0000-4000-8000-000000000001");
		$skin = self::skin(); //gets a random ID
		$add = fn() => [PlayerListEntry::createAdditionEntry($uuid, 5, "npc", $skin)];
		$this->assertSameForEveryVersion(fn() => PlayerListPacket::add($add()), fn() => PlayerListPacket::create($add()));
	}

	public function testPlayerListRemove() : void{
		$uuid = Uuid::fromString("00000000-0000-4000-8000-000000000001");
		$this->assertSameForEveryVersion(function() use ($uuid) : PlayerListPacket{
			$entry = new PlayerListEntry(); //the kind of entry is only in the name of the method
			$entry->uuid = $uuid;
			return PlayerListPacket::remove([$entry]);
		}, fn() => PlayerListPacket::create([PlayerListEntry::createRemovalEntry($uuid)]));
	}

	public function testPlaySoundWithSixArguments() : void{
		$this->assertSameForEveryVersion(
			fn() => PlaySoundPacket::create("random.levelup", 1, 2, 3, 0.5, 1.5),
			fn() => PlaySoundPacket::create("random.levelup", 1, 2, 3, 0.5, 1.5, 0, false, null, null, null, null)
		);
	}

	public function testPlaySoundWithSevenArguments() : void{
		$this->assertSameForEveryVersion(
			fn() => PlaySoundPacket::create("random.levelup", 1, 2, 3, 0.5, 1.5, null),
			fn() => PlaySoundPacket::create("random.levelup", 1, 2, 3, 0.5, 1.5, 0, false, null, null, null, null)
		);
	}

	public function testAddActorWithThirteenArguments() : void{
		$pos = new Vector3(1, 2, 3);
		$this->assertSameForEveryVersion(
			fn() => AddActorPacket::create(5, 5, "minecraft:villager_v2", $pos, null, 1, 2, 3, 4, [], [], new PropertySyncData([], []), []),
			fn() => AddActorPacket::create(5, 5, "minecraft:villager_v2", $pos, null, 1, 2, 3, 4, [], [], new PropertySyncData([], []), [], null)
		);
	}

	public function testActorEventWithThreeArguments() : void{
		$this->assertSameForEveryVersion(
			fn() => ActorEventPacket::create(5, ActorEvent::HURT_ANIMATION, 7),
			fn() => ActorEventPacket::create(5, ActorEvent::HURT_ANIMATION, 7, null)
		);
	}

	public function testStandardParticleWithoutVersion() : void{
		$pos = new Vector3(1, 2, 3);
		$this->assertSameForEveryVersion(
			fn() => LevelEventPacket::standardParticle(ParticleIds::HEART, 0, $pos),
			fn() => LevelEventPacket::standardParticle(ParticleIds::HEART, 0, $pos, ProtocolInfo::CURRENT_PROTOCOL)
		);
	}

	public function testEncodeAndDecodeDefaultToTheNewestVersion() : void{
		$packet = PlaySoundPacket::create("random.levelup", 1, 2, 3, 0.5, 1.5);
		$packet->encode($old = new ByteBufferWriter());
		$packet->encode($current = new ByteBufferWriter(), ProtocolInfo::CURRENT_PROTOCOL);
		self::assertSame($current->getData(), $old->getData());

		$decoded = new PlaySoundPacket();
		$decoded->decode(new ByteBufferReader($old->getData()));
		self::assertEquals($packet, $decoded);
	}
}
