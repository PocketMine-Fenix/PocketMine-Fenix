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
use pocketmine\fenix\multiversion\fixture\PacketFixtures;
use pocketmine\fenix\multiversion\fixture\RoundTripRunner;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketAssembler;
use pocketmine\network\mcpe\protocol\types\command\CommandData;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandOverload;
use pocketmine\network\mcpe\protocol\types\command\CommandParameter;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use pocketmine\network\mcpe\protocol\types\ParticleIds;
use pocketmine\utils\Utils;
use function dirname;
use function explode;
use function sha1;

/**
 * Encodes packets with all kinds of contents for every version. Run twice by PacketCopyBytesTest: with the adjusted packet classes, and
 * (packet-hashes.php, in another process) with the library's own.
 */
final class PacketHashes{

	/**
	 * @param bool $everyPacket false: only the packets that have an adjusted copy
	 *
	 * @return string[] packet and version => hash of the encoded packet, or the error
	 * @phpstan-return array<string, string>
	 */
	public static function make(bool $everyPacket) : array{
		$copies = ProtocolCopies::getAll(dirname(__DIR__, 4));
		$hashes = [];
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			foreach(RoundTripRunner::poolPackets() as $class){
				if(!$everyPacket && !isset($copies[$class])){
					continue;
				}
				foreach(Utils::stringifyKeys(RoundTripRunner::casesFor($class)) as $label => $mode){
					$variant = (int) (explode("/v", $label, 2)[1] ?? 0);
					$packet = PacketFixtures::build($class, $protocolId, RoundTripRunner::MODES[$mode], $variant);
					$hashes[RoundTripRunner::shortName($class) . " $label@$protocolId"] = self::hash($packet, $protocolId);
				}
			}
			$hashes["command list@$protocolId"] = self::hash(self::commandList($protocolId), $protocolId);
			$hashes["particle@$protocolId"] = self::hash(LevelEventPacket::standardParticle(ParticleIds::BREEZE_WIND_EXPLOSION, 1, new Vector3(1, 2, 3), $protocolId), $protocolId);
		}
		return $hashes;
	}

	private static function hash(DataPacket $packet, int $protocolId) : string{
		$out = new ByteBufferWriter();
		try{
			$packet->encode($out, $protocolId);
		}catch(\InvalidArgumentException $e){ //some things do not exist in every version
			return $e->getMessage();
		}
		return sha1($out->getData());
	}

	private static function commandList(int $protocolId) : AvailableCommandsPacket{
		$enum = new CommandHardEnum("options", ["on", "off"]);
		$softEnum = new CommandSoftEnum("players", ["Steve", "Alex"]);
		$commands = [];
		$listAliases = new CommandHardEnum("ListAliases", ["list", "players"]);
		foreach([["stop", null], ["list", $listAliases], ["third", null], ["list", null]] as [$name, $aliases]){ //two labels may differ only in case
			$commands[] = new CommandData($name, "description of $name", 0, CommandPermissions::NORMAL, $aliases, [
				new CommandOverload(false, [CommandParameter::standard("args", AvailableCommandsPacket::convertArg($protocolId, AvailableCommandsPacket::ARG_TYPE_RAWTEXT), 0, true)]),
				new CommandOverload(false, [CommandParameter::enum("option", $enum, 0), CommandParameter::softEnum("player", $softEnum, 0), CommandParameter::postfixed("level", "l")]),
			], []);
		}
		return AvailableCommandsPacketAssembler::assemble($commands, [$enum], [$softEnum]);
	}
}
