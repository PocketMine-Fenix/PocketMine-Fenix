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

/**
 * Writes PocketMine-Fenix's adjusted copies of a few packet classes of nethergamesmc/bedrock-protocol to
 * generated/network/mcpe/protocol. The "classmap" entry in composer.json makes them win over the library's classes.
 *
 * The library changed these classes in ways that break published PocketMine-MP API 5 plugins (new required parameters,
 * removed methods, private fields). A copy only adds what those plugins use; packets no plugin touched are encoded to
 * the same bytes (tests/phpunit/fenix/compat/PacketCopyBytesTest.php). The rest of the glue is in src/fenix/compat.
 *
 * It runs first in "composer update-codegen", must be run again after every update of the library, and stops with an
 * error when a replacement no longer matches: look at what the library changed and adjust or delete the replacement.
 * Delete an entry when the library accepts the old form again; delete all of this when there are no entries left. When
 * a class is added or removed here, change exclude-from-classmap in composer.json too and run composer dump-autoload.
 *
 * It must not load any class of the server: in CI it runs while the copies are deleted.
 */

namespace pocketmine\build\fenix_protocol_copies;

use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function is_dir;
use function mkdir;
use function preg_replace;
use function str_replace;
use function substr_count;
use const PHP_EOL;
use const STDERR;

const LIBRARY = "vendor/nethergamesmc/bedrock-protocol/src";
const OUTPUT = "generated/network/mcpe/protocol";

/** file => [exact text in the library => replacement]; each text must occur exactly once */
const COPIES = [
	"DataPacket.php" => [
		'final public function decode(ByteBufferReader $in, int $protocolId) : void{' =>
			'final public function decode(ByteBufferReader $in, int $protocolId = ProtocolInfo::CURRENT_PROTOCOL) : void{',
		'final public function encode(ByteBufferWriter $out, int $protocolId) : void{' =>
			'final public function encode(ByteBufferWriter $out, int $protocolId = ProtocolInfo::CURRENT_PROTOCOL) : void{',
	],

	"AddActorPacket.php" => [
		"\t\t?PassengerOfBlockData \$passengerBlockData,\n" => "\t\t?PassengerOfBlockData \$passengerBlockData = null,\n",
	],

	"ActorEventPacket.php" => [
		'int $eventData, ?Vector3 $firePosition) : self{' => 'int $eventData, ?Vector3 $firePosition = null) : self{',
	],

	"LevelEventPacket.php" => [
		'Vector3 $position, int $protocolId) : self{' => 'Vector3 $position, int $protocolId = ProtocolInfo::CURRENT_PROTOCOL) : self{',
	],

	"PlaySoundPacket.php" => [
		//nullable: for a while the 7th parameter was ?int $serverSoundHandle, and plugins pass null
		"\t\tint \$loopCount,\n" => "\t\t?int \$loopCount = 0,\n",
		"\t\tbool \$bypassListenerRangeCheck,\n" => "\t\tbool \$bypassListenerRangeCheck = false,\n",
		"\t\t?int \$serverSoundHandle,\n" => "\t\t?int \$serverSoundHandle = null,\n",
		"\t\t?float \$playbackPositionSeconds,\n" => "\t\t?float \$playbackPositionSeconds = null,\n",
		"\t\t?float \$startDelaySeconds,\n" => "\t\t?float \$startDelaySeconds = null,\n",
		"\t\t?SoundAttachOptions \$soundAttachOptions,\n" => "\t\t?SoundAttachOptions \$soundAttachOptions = null,\n",
		'$result->loopCount = $loopCount;' => '$result->loopCount = $loopCount ?? 0;',
	],

	"PlayerListPacket.php" => [
		"\t/**\n\t * @return PlayerListEntry[]\n\t */\n\tpublic function getEntries() : array{" => <<<'CODE'
	/**
	 * @deprecated use create()
	 * @param PlayerListEntry[] $entries
	 */
	public static function add(array $entries) : self{
		foreach($entries as $entry){
			$entry->type = self::TYPE_ADD;
		}
		return self::create($entries);
	}

	/**
	 * @deprecated use create()
	 * @param PlayerListEntry[] $entries
	 */
	public static function remove(array $entries) : self{
		foreach($entries as $entry){
			$entry->type = self::TYPE_REMOVE;
		}
		return self::create($entries);
	}

	/**
	 * @return PlayerListEntry[]
	 */
	public function getEntries() : array{
CODE,
	],

	"SetScorePacket.php" => [
		"\tprivate array \$entries = [];\n" => <<<'CODE'
	public array $entries = [];
	/**
	 * @deprecated use ScorePacketEntryAction on each entry
	 * TYPE_CHANGE or TYPE_REMOVE; if set, it decides the action of every entry (TYPE_CHANGE: of those with a $type).
	 */
	public ?int $type = null;

CODE,
		<<<'CODE'
	 * @param ScorePacketEntry[] $entries
	 * @phpstan-param list<ScorePacketEntry> $entries
	 */
	public static function create(array $entries) : self{
		$result = new self;
CODE => <<<'CODE'
	 * @param ScorePacketEntry[]|int  $entries       entries, or TYPE_* in the old form create(type, entries)
	 * @param ScorePacketEntry[]|null $legacyEntries entries in the old form
	 * @phpstan-param list<ScorePacketEntry>|int  $entries
	 * @phpstan-param list<ScorePacketEntry>|null $legacyEntries
	 */
	public static function create(array|int $entries, ?array $legacyEntries = null) : self{
		$result = new self;
		if(!is_array($entries)){
			$result->type = $entries;
			$entries = $legacyEntries ?? [];
		}
CODE,
		"use function count;\n" => "use function count;\nuse function is_array;\n",
		'public function getEntries() : array{ return $this->entries; }' => <<<'CODE'
public function getEntries() : array{
		$this->applyLegacyType();
		return $this->entries;
	}

	private function applyLegacyType() : void{
		if($this->type === null){
			return;
		}
		foreach($this->entries as $entry){
			if($this->type === self::TYPE_REMOVE){
				$entry->action = ScorePacketEntryAction::REMOVE;
			}elseif($entry->type !== null){ //otherwise the plugin already uses $action
				$entry->action = self::actionFromLegacyEntryType($entry->type) ?? throw new \InvalidArgumentException("Unknown entry type $entry->type");
			}
		}
	}
CODE,
		"protected function encodePayload(ByteBufferWriter \$out, int \$protocolId) : void{\n" =>
			"protected function encodePayload(ByteBufferWriter \$out, int \$protocolId) : void{\n\t\t\$this->applyLegacyType();\n",
	],

	"types/ScorePacketEntry.php" => [
		"\tpublic ScorePacketEntryAction \$action;\n" => <<<'CODE'
	public ScorePacketEntryAction $action;
	/**
	 * @deprecated use $action
	 * TYPE_PLAYER, TYPE_ENTITY or TYPE_FAKE_PLAYER; only read when SetScorePacket::$type is TYPE_CHANGE.
	 */
	public ?int $type = null;

CODE,
	],

	//Commando and similar plugins change the command list in DataPacketSendEvent: they find a command by its name in
	//$commandData, assign CommandOverload objects to $overloads and put CommandEnum objects in $softEnums
	"AvailableCommandsPacket.php" => [
		"\t/**\n\t * @var CommandRawData[]\n\t * @phpstan-var list<CommandRawData>\n\t */" =>
			"\t/**\n\t * @var CommandRawData[] keyed by command label or name, except in a decoded packet\n\t * @phpstan-var array<CommandRawData>\n\t */",
		"\t * @phpstan-param list<CommandRawData>               \$commandData\n" =>
			"\t * @phpstan-param array<CommandRawData>              \$commandData\n",
		"\t/**\n\t * @var CommandSoftEnum[]\n\t * @phpstan-var list<CommandSoftEnum>\n\t */" =>
			"\t/**\n\t * @var CommandSoftEnum[]|CommandEnum[]\n\t * @phpstan-var array<CommandSoftEnum|CommandEnum>\n\t */",
		"\tpublic array \$softEnums = [];\n" => <<<'CODE'
	public array $softEnums = [];
	/**
	 * @internal the soft enums that the numbers in raw overloads refer to, for LegacyCommandList
	 * @var CommandSoftEnum[]|CommandEnum[]
	 * @phpstan-var array<CommandSoftEnum|CommandEnum>
	 */
	public array $originalSoftEnums = [];

CODE,
		"\t\t\$result->softEnums = \$softEnums;\n" => "\t\t\$result->softEnums = \$result->originalSoftEnums = \$softEnums;\n",
		"\t\t\t\$this->softEnums[] = CommandSoftEnum::read(\$in);\n\t\t}\n" => "\t\t\t\$this->softEnums[] = CommandSoftEnum::read(\$in);\n\t\t}\n\t\t\$this->originalSoftEnums = \$this->softEnums;\n",
		"use pocketmine\\network\\mcpe\\protocol\\types\\command\\CommandParameterTypes as ArgTypes;\n" =>
			"use pocketmine\\network\\mcpe\\protocol\\types\\command\\CommandEnum;\nuse pocketmine\\network\\mcpe\\protocol\\types\\command\\CommandParameterTypes as ArgTypes;\n",
		"use pocketmine\\network\\mcpe\\protocol\\serializer\\AvailableCommandsPacketAssembler;\n" =>
			"use pocketmine\\fenix\\compat\\LegacyCommandList;\nuse pocketmine\\network\\mcpe\\protocol\\serializer\\AvailableCommandsPacketAssembler;\n",
		"protected function encodePayload(ByteBufferWriter \$out, int \$protocolId) : void{\n" => <<<'CODE'
protected function encodePayload(ByteBufferWriter $out, int $protocolId) : void{
		$compiled = LegacyCommandList::compile($this, $protocolId);
		if($compiled !== $this){
			$compiled->encodePayload($out, $protocolId);
			return;
		}

CODE,
	],

	"serializer/AvailableCommandsPacketAssembler.php" => [
		"\t/**\n\t * @var CommandRawData[]\n\t * @phpstan-var list<CommandRawData>\n\t */" =>
			"\t/**\n\t * @var CommandRawData[]\n\t * @phpstan-var array<CommandRawData>\n\t */",
		'$this->commandData[] = new CommandRawData(' => '$rawData = new CommandRawData(',
		"\t\t\toverloads: \$rawOverloadData\n\t\t);\n" => <<<'CODE'
			overloads: $rawOverloadData
		);
		if(isset($this->commandData[$commandData->getName()])){
			$this->commandData[] = $rawData; //the client gets both, as from the library
		}else{
			$this->commandData[$commandData->getName()] = $rawData;
		}

CODE,
	],

	"serializer/AvailableCommandsPacketDisassembler.php" => [
		"use pocketmine\\network\\mcpe\\protocol\\AvailableCommandsPacket;\n" =>
			"use pocketmine\\fenix\\compat\\LegacyCommandList;\nuse pocketmine\\network\\mcpe\\protocol\\AvailableCommandsPacket;\n",
		"\t\t\$result = new self(\$packet);\n" => "\t\t\$packet = LegacyCommandList::compile(\$packet, null);\n\t\t\$result = new self(\$packet);\n",
	],

	"types/command/raw/CommandRawData.php" => [
		"\t\tprivate string \$name,\n" => "\t\tpublic string \$name,\n",
		"\t\tprivate string \$description,\n" => "\t\tpublic string \$description,\n",
		"\t\tprivate int \$flags,\n" => "\t\tpublic int \$flags,\n",
		"\t\tprivate array \$overloads,\n" => "\t\tpublic array \$overloads,\n",
		"\t * @param CommandOverloadRawData[] \$overloads\n" => "\t * @param CommandOverloadRawData[]|CommandOverload[] \$overloads\n",
		"\t * @phpstan-param list<CommandOverloadRawData> \$overloads\n" => "\t * @phpstan-param array<CommandOverloadRawData|CommandOverload> \$overloads\n",
		"use pocketmine\\network\\mcpe\\protocol\\types\\command\\CommandPermissions;\n" =>
			"use pocketmine\\network\\mcpe\\protocol\\types\\command\\CommandOverload;\nuse pocketmine\\network\\mcpe\\protocol\\types\\command\\CommandPermissions;\n",
	],
];

function fail(string $message) : never{
	fwrite(STDERR, "build/codegen/fenix-protocol-copies.php: $message" . PHP_EOL);
	exit(1);
}

$root = dirname(__DIR__, 2);
foreach(COPIES as $file => $replacements){
	$source = @file_get_contents("$root/" . LIBRARY . "/$file");
	if($source === false){
		fail("$file is not in the library any more");
	}
	$code = str_replace("\r\n", "\n", $source);
	foreach($replacements as $search => $replace){
		$matches = substr_count($code, $search);
		if($matches !== 1){
			fail("expected exactly 1 match but found $matches in $file for:" . PHP_EOL . $search);
		}
		$code = str_replace($search, $replace, $code);
	}
	$code = preg_replace('/^<\?php\n/', "<?php\n\n//Changed copy of " . LIBRARY . "/$file, made for PocketMine-Fenix\n//by build/codegen/fenix-protocol-copies.php. Do not edit this file.\n", $code, 1, $headers);
	if($code === null || $headers !== 1){
		fail("$file does not start with <?php");
	}

	$output = "$root/" . OUTPUT . "/$file";
	if(!is_dir(dirname($output)) && !mkdir(dirname($output), 0777, true)){
		fail("cannot create " . dirname($output));
	}
	if(file_put_contents($output, $code) === false){
		fail("cannot write $output");
	}
}
echo "Wrote " . count(COPIES) . " adjusted packet classes to " . OUTPUT . PHP_EOL;
