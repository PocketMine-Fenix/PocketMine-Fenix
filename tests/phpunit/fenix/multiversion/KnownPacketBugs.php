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

namespace pocketmine\fenix\multiversion;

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
 *
 * Each reason names the NetherGamesMC/BedrockProtocol pull request that fixes it. The BookEditPacket entry (pull request
 * #129) is gone: Axolotl-PM fixed that bug in the library (axolotl-pm/BedrockProtocol commit 83edb33bd, "Symmetric
 * BookEditPacket encode and decode", 2026-12-02), which is in the history of the pinned NetherGamesMC/BedrockProtocol
 * commit, so #129 is no longer needed.
 */
final class KnownPacketBugs{

	/**
	 * @phpstan-return list<array{packet: string, modes: list<string>, min: int|null, max: int|null, reason: string}>
	 */
	public static function all() : array{
		// the fix for each bug is a pull request to NetherGamesMC/BedrockProtocol, from the fork PocketMine-Fenix/BedrockProtocol
		$upstream = fn(int $pullRequest) : string => "Upstream bug: NetherGamesMC/BedrockProtocol (vendor/nethergamesmc/bedrock-protocol), " .
			"waiting for its pull request #$pullRequest.";
		return [
			[
				"packet" => "StartGamePacket", "modes" => [], "min" => null, "max" => null,
				"reason" => "decodePayload() passes the uninitialized non-nullable property \$serverTelemetryData by reference to " .
					"LevelSettings::read(), which throws Error 'Cannot access uninitialized non-nullable property ... by reference' on every " .
					"protocol, so no StartGamePacket can be decoded (proxies, packet tools, tools/generate-bedrock-data-from-packets.php). " .
					"Fix: initialize the property (or read into a local) before the call. " . $upstream(128),
			],
			[
				"packet" => "InventorySlotPacket", "modes" => [], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_21_2,
				"reason" => "For protocols < 1.21.20 decodePayload() never assigns \$containerName, and encodePayload() throws " .
					"InvalidArgumentException('ContainerName must be set') even though that field is not written for these protocols. " .
					"A decoded packet cannot be re-encoded. " . $upstream(132),
			],
			[
				"packet" => "DisconnectPacket", "modes" => ["zero"], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_21_2,
				"reason" => "For protocols < 1.21.20 decodePayload() never assigns \$filteredMessage; re-encoding a decoded packet whose " .
					"message is null reads the uninitialized property (Error). Expected: filteredMessage = null. " . $upstream(132),
			],
			[
				"packet" => "BiomeDefinitionListPacket", "modes" => ["zero", "sample"], "min" => ProtocolInfo::PROTOCOL_1_21_80, "max" => null,
				"reason" => "For >= 1.21.80 decodePayload() appends to \$definitionData / \$strings without initializing them: an empty list " .
					"leaves the property uninitialized (re-encode throws Error), and a reused instance accumulates stale entries. " . $upstream(132),
			],
			[
				"packet" => "CameraInstructionPacket", "modes" => ["sample", "rich"], "min" => null, "max" => ProtocolInfo::PROTOCOL_1_20_10,
				"reason" => "Protocols < 1.20.30 send camera instructions as NBT: CameraFadeInstructionColor::toNBT() writes keys r/g/b " .
					"but fromNBT() reads red/green/blue, so decoding a fade instruction throws NoSuchTagException('Tag \"red\" does not exist'). " . $upstream(130),
			],
			[
				"packet" => "CameraPresetsPacket", "modes" => ["rich"], "min" => ProtocolInfo::PROTOCOL_1_21_50, "max" => ProtocolInfo::PROTOCOL_1_21_50,
				"reason" => "For 1.21.50 only, CameraPreset::read() reads aimAssist as optional<bool> but write() writes optional<CameraPresetAimAssist> " .
					"(the full struct): the decoder leaves the struct bytes unread. Clientbound: a 1.21.50 client receives a malformed preset " .
					"whenever aim assist is set. " . $upstream(131),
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
