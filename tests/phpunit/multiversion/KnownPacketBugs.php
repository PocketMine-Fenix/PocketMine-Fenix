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

namespace pocketmine\multiversion;

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use function in_array;

/**
 * Real encoder/decoder bugs found by {@see PacketRoundTripTest} in code this test suite does not own
 * (the protocol library). They are reported as "incomplete" instead of failing, so the suite stays green
 * while the bug is tracked; the reason is printed with every affected case.
 *
 * When a bug gets fixed, the matching cases start passing again. By default that is silent (so the suite
 * runs unchanged against older and newer protocol libraries); run with MULTIVERSION_STRICT_KNOWN_BUGS=1
 * to turn stale entries into failures, and delete them.
 *
 * Fields: packet short name, case modes affected ([] = all), first and last affected protocol
 * (null = open-ended), precise reason.
 *
 * NEVER add an entry for a fixture limitation: those belong in {@see PacketRoundTripTest::skippedPackets()}.
 */
final class KnownPacketBugs{

	/**
	 * @phpstan-return list<array{packet: string, modes: list<string>, min: int|null, max: int|null, reason: string}>
	 */
	public static function all() : array{
		return [
			[
				"packet" => "ResourcePackClientResponsePacket", "modes" => [], "min" => null, "max" => null,
				"reason" => "encodePayload() has its protocol condition inverted: it writes the >= 1.26.40 layout (VarInt status + inner-type string) " .
					"for protocols < 1.26.40 and the legacy layout (Byte status+1, LShort pack count) for >= 1.26.40, while decodePayload() " .
					"is correct. Serverbound, so the server itself never encodes it. Fixed in NetherGamesMC/BedrockProtocol master.",
			],
			[
				"packet" => "StartGamePacket", "modes" => [], "min" => null, "max" => null,
				"reason" => "decodePayload() passes the uninitialized non-nullable property \$serverTelemetryData by reference to " .
					"LevelSettings::read(), which throws Error 'Cannot access uninitialized non-nullable property ... by reference' on every " .
					"protocol. Any StartGamePacket decode fails (e.g. tools/generate-bedrock-data-from-packets.php). Also in NetherGamesMC master.",
			],
			[
				"packet" => "InventorySlotPacket", "modes" => [], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_21_2,
				"reason" => "For protocols < 1.21.20 decodePayload() never assigns \$containerName, and encodePayload() throws " .
					"InvalidArgumentException('ContainerName must be set') even though that field is not written for these protocols. " .
					"A decoded packet cannot be re-encoded. Also in NetherGamesMC master.",
			],
			[
				"packet" => "DisconnectPacket", "modes" => ["zero"], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_21_2,
				"reason" => "For protocols < 1.21.20 decodePayload() never assigns \$filteredMessage; re-encoding a decoded packet whose " .
					"message is null reads the uninitialized property (Error). Expected: filteredMessage = null. Also in NetherGamesMC master.",
			],
			[
				"packet" => "BookEditPacket", "modes" => ["sample", "rich"], "min" => ProtocolInfo::PROTOCOL_1_26_0, "max" => null,
				"reason" => "For >= 1.26.0, TYPE_REPLACE_PAGE / TYPE_ADD_PAGE encode pageNumber with VarInt::writeUnsignedInt() but " .
					"decode it with VarInt::readSignedInt() (the other page fields are signed both ways): pageNumber 1 decodes as -1. " .
					"Also in NetherGamesMC master.",
			],
			[
				"packet" => "BiomeDefinitionListPacket", "modes" => ["zero", "sample"], "min" => ProtocolInfo::PROTOCOL_1_21_80, "max" => null,
				"reason" => "For >= 1.21.80 decodePayload() appends to \$definitionData / \$strings without initializing them: an empty list " .
					"leaves the property uninitialized (re-encode throws Error), and a reused instance accumulates stale entries. " .
					"Also in NetherGamesMC master.",
			],
			[
				"packet" => "StructureTemplateDataResponsePacket", "modes" => ["zero"], "min" => null, "max" => null,
				"reason" => "decodePayload() leaves ?CacheableNbt \$nbt uninitialized when the 'has NBT' flag is false (expected null); " .
					"re-encoding reads the uninitialized property (Error). Also in NetherGamesMC master.",
			],
			[
				"packet" => "CameraInstructionPacket", "modes" => ["sample", "rich"], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_20_10,
				"reason" => "Protocols < 1.20.30 send camera instructions as NBT: CameraFadeInstructionColor::toNBT() writes keys r/g/b " .
					"but fromNBT() reads red/green/blue, so decoding a fade instruction throws NoSuchTagException('Tag \"red\" does not exist'). " .
					"Also in NetherGamesMC master.",
			],
			[
				"packet" => "CameraPresetsPacket", "modes" => ["rich"], "min" => ProtocolInfo::PROTOCOL_1_21_50, "max" => ProtocolInfo::PROTOCOL_1_21_50,
				"reason" => "For 1.21.50 only, CameraPreset::read() reads aimAssist as optional<bool> but write() writes optional<CameraPresetAimAssist> " .
					"(full struct): the decoder leaves the struct bytes unread. Clientbound: a 1.21.50 client receives a malformed preset when " .
					"aim assist is set. Also in NetherGamesMC master.",
			],
			[
				"packet" => "ClientboundTextureShiftPacket", "modes" => ["zero", "sample"], "min" => null, "max" => null,
				"reason" => "decodePayload() appends to \$allSteps without initializing it: with zero steps the property stays uninitialized and " .
					"re-encoding throws Error. Expected: \$this->allSteps = [] before the loop. Also in NetherGamesMC master.",
			],
			[
				"packet" => "PlayerListPacket", "modes" => ["rich"], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_26_30,
				"reason" => "For protocols < 1.26.40 decodePayload() never assigns PlayerListEntry::\$type (the type is packet-wide in the legacy " .
					"layout); encodePayload() then reads the uninitialized \$entry->type (Error). Fixed in NetherGamesMC master.",
			],
			[
				"packet" => "ClientboundAttributeLayerSyncPacket", "modes" => ["rich"], "min" => null, "max" => null,
				"reason" => "AttributeEnvironment::write() writes each AttributeValue with write(), i.e. without the VarInt type ID, while " .
					"AttributeEnvironment::read() uses AttributeValue::read(), which expects that type ID first. Any UpdateEnvironment payload " .
					"with attributes is malformed on the wire. Fixed in NetherGamesMC master (AttributeValue::writeWithType()).",
			],
			[
				"packet" => "PrimitiveShapesPacket", "modes" => ["rich"], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_26_10,
				"reason" => "PacketShapeData::write() has the protocol gates of two optional floats swapped: it writes totalTimeLeft only for " .
					">= 1.26.20 and maximumRenderDistance for every protocol, while read() reads totalTimeLeft always and maximumRenderDistance " .
					"only for >= 1.26.20. Clients < 1.26.20 receive maximumRenderDistance in the totalTimeLeft slot. Fixed in NetherGamesMC master.",
			],
		];
	}

	/**
	 * Returns the reason of the known bug matching this case, or null.
	 */
	public static function find(string $packetShortName, string $modeName, int $protocolId) : ?string{
		foreach(self::all() as $bug){
			if(
				$bug["packet"] === $packetShortName &&
				($bug["modes"] === [] || in_array($modeName, $bug["modes"], true)) &&
				($bug["min"] === null || $protocolId >= $bug["min"]) &&
				($bug["max"] === null || $protocolId <= $bug["max"])
			){
				return $bug["reason"];
			}
		}
		return null;
	}
}
