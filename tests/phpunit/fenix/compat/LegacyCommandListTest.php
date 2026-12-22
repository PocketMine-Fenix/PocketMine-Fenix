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
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\command\SimpleCommandMap;
use pocketmine\event\HandlerListManager;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketAssembler;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketDisassembler;
use pocketmine\network\mcpe\protocol\types\command\CommandData;
use pocketmine\network\mcpe\protocol\types\command\CommandEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandOverload;
use pocketmine\network\mcpe\protocol\types\command\CommandParameter;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\utils\Utils;
use function array_diff_key;
use function array_map;
use function array_values;

/**
 * Replays what plugins with a copy of the Commando library from before October 2025 do with the command list, through
 * NetworkSession::sendDataPacket() and DataPacketSendEvent, for every version. The client must receive what the current
 * API would have sent.
 */
final class LegacyCommandListTest extends TestCase{
	private const ARGUMENT_TYPES = [
		"amount" => AvailableCommandsPacket::ARG_TYPE_INT,
		"value" => AvailableCommandsPacket::ARG_TYPE_FLOAT,
		"player" => AvailableCommandsPacket::ARG_TYPE_TARGET,
		"slot" => AvailableCommandsPacket::ARG_TYPE_EQUIPMENT_SLOT,
		"name" => AvailableCommandsPacket::ARG_TYPE_STRING,
		"block" => AvailableCommandsPacket::ARG_TYPE_INT_POSITION,
		"position" => AvailableCommandsPacket::ARG_TYPE_POSITION,
		"message" => AvailableCommandsPacket::ARG_TYPE_MESSAGE,
		"text" => AvailableCommandsPacket::ARG_TYPE_RAWTEXT,
		"json" => AvailableCommandsPacket::ARG_TYPE_JSON,
		"states" => AvailableCommandsPacket::ARG_TYPE_BLOCK_STATES,
		"command" => AvailableCommandsPacket::ARG_TYPE_COMMAND,
	];

	private Plugin $plugin;

	protected function setUp() : void{
		$this->plugin = self::createStub(Plugin::class);
	}

	protected function tearDown() : void{
		HandlerListManager::global()->unregisterAll($this->plugin);
	}

	/**
	 * The command list as NetworkSession::syncAvailableCommands() makes it.
	 *
	 * @param CommandOverload[][] $overloads command name => overloads that replace the default one
	 * @param CommandSoftEnum[]   $softEnums
	 * @phpstan-param array<string, list<CommandOverload>> $overloads
	 * @phpstan-param list<CommandSoftEnum> $softEnums
	 */
	private static function commandList(int $protocolId, array $overloads = [], array $softEnums = []) : AvailableCommandsPacket{
		$commands = [];
		foreach(["stop" => ["halt", "stop"], "faction" => ["f", "faction"], "eco" => null, "list" => null] as $name => $aliases){
			$commands[] = new CommandData(
				$name,
				"description of $name",
				0,
				CommandPermissions::NORMAL,
				$aliases !== null ? new CommandHardEnum($name . "Aliases", $aliases) : null,
				$overloads[$name] ?? [new CommandOverload(false, [CommandParameter::standard("args", AvailableCommandsPacket::convertArg($protocolId, AvailableCommandsPacket::ARG_TYPE_RAWTEXT), 0, true)])],
				[]
			);
		}
		return AvailableCommandsPacketAssembler::assemble($commands, [], $softEnums);
	}

	/**
	 * What old copies of Commando generate: "/faction create", "/faction color <red|blue>" and one overload with every
	 * type of argument.
	 *
	 * @return CommandOverload[]
	 * @phpstan-return list<CommandOverload>
	 */
	private static function commandoOverloads() : array{
		$subCommand = new CommandParameter();
		$subCommand->paramName = "create";
		$subCommand->paramType = AvailableCommandsPacket::ARG_FLAG_VALID | AvailableCommandsPacket::ARG_FLAG_ENUM;
		$subCommand->isOptional = false;
		$subCommand->enum = new CommandEnum("create", ["create"]);

		$color = new CommandParameter();
		$color->paramName = "color";
		$color->paramType = AvailableCommandsPacket::ARG_FLAG_VALID | AvailableCommandsPacket::ARG_FLAG_ENUM;
		$color->isOptional = true;
		$color->enum = new CommandEnum("", ["red", "blue"]);
		$renamed = new \ReflectionProperty(CommandEnum::class, "enumName");
		$renamed->setValue($color->enum, "enum#1");

		$arguments = [];
		foreach(self::ARGUMENT_TYPES as $name => $type){
			$argument = new CommandParameter();
			$argument->paramName = $name;
			$argument->paramType = AvailableCommandsPacket::ARG_FLAG_VALID | $type;
			$argument->isOptional = false;
			$arguments[] = $argument;
		}

		return [new CommandOverload(false, [$subCommand]), new CommandOverload(false, [$subCommand, $color]), new CommandOverload(false, $arguments)];
	}

	/**
	 * The same as commandoOverloads(), with the current API.
	 *
	 * @return CommandOverload[]
	 * @phpstan-return list<CommandOverload>
	 */
	private static function currentOverloads(int $protocolId) : array{
		$subCommand = CommandParameter::enum("create", new CommandHardEnum("create", ["create"]), 0);
		$arguments = [];
		foreach(self::ARGUMENT_TYPES as $name => $type){
			$arguments[] = CommandParameter::standard($name, AvailableCommandsPacket::convertArg($protocolId, $type));
		}
		return [
			new CommandOverload(false, [$subCommand]),
			new CommandOverload(false, [$subCommand, CommandParameter::enum("color", new CommandHardEnum("enum#1", ["red", "blue"]), 0, true)]),
			new CommandOverload(false, $arguments)
		];
	}

	/**
	 * Commando's PacketHooker, with SimplePacketHandler's interceptor: change the packet, send it again and cancel the event.
	 */
	private function hookOldCommando(string $ownCommand) : void{
		$isIntercepting = false;
		$getCommand = fn(string $name) : bool => $name === $ownCommand; //CommandMap::getCommand() only takes strings
		SendOnlySession::listen($this->plugin, function(DataPacketSendEvent $event) use (&$isIntercepting, $getCommand) : void{
			foreach($event->getPackets() as $packet){
				/** @var bool $isIntercepting changed by the nested call below */
				if(!$packet instanceof AvailableCommandsPacket || $isIntercepting){
					continue;
				}
				foreach(Utils::promoteKeys($packet->commandData) as $commandName => $commandData){
					if($getCommand($commandName)){ /** @phpstan-ignore argument.type */
						$packet->commandData[$commandName]->overloads = self::commandoOverloads();
					}
				}
				$packet->softEnums = ["players" => new CommandEnum("players", ["Steve", "Alex"])];
				$isIntercepting = true;
				$event->getTargets()[0]->sendDataPacket($packet);
				$isIntercepting = false;
				$event->cancel();
			}
		});
	}

	private static function send(AvailableCommandsPacket $packet, int $protocolId) : AvailableCommandsPacket{
		$session = SendOnlySession::create($protocolId);
		$session->sendDataPacket($packet);
		$sent = SendOnlySession::takeSent($session);
		self::assertCount(1, $sent);

		$received = new AvailableCommandsPacket();
		$in = new ByteBufferReader($sent[0]);
		$received->decode($in, $protocolId);
		self::assertSame(0, $in->getUnreadLength());
		return $received;
	}

	/**
	 * The order of the tables inside the packet may differ; what the client makes of them may not.
	 */
	private static function assertClientSees(AvailableCommandsPacket $expected, AvailableCommandsPacket $received, int $protocolId) : void{
		$out = new ByteBufferWriter();
		$expected->encode($out, $protocolId);
		$expected = new AvailableCommandsPacket();
		$expected->decode(new ByteBufferReader($out->getData()), $protocolId);
		self::assertEquals(
			AvailableCommandsPacketDisassembler::disassemble($expected),
			AvailableCommandsPacketDisassembler::disassemble($received),
			"protocol $protocolId"
		);
	}

	public function testOldCommando() : void{
		$this->hookOldCommando("faction");
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$received = self::send(self::commandList($protocolId), $protocolId);
			self::assertClientSees(self::commandList($protocolId, ["faction" => self::currentOverloads($protocolId)], [new CommandSoftEnum("players", ["Steve", "Alex"])]), $received, $protocolId);
		}
	}

	public function testTwoPluginsWithTheirOwnCopyOfCommando() : void{
		$this->hookOldCommando("faction");
		$this->hookOldCommando("eco");
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$received = self::send(self::commandList($protocolId), $protocolId);
			self::assertClientSees(self::commandList($protocolId, [
				"faction" => self::currentOverloads($protocolId),
				"eco" => self::currentOverloads($protocolId)
			], [new CommandSoftEnum("players", ["Steve", "Alex"])]), $received, $protocolId);
		}
	}

	/**
	 * Current copies of Commando take the packet apart with AvailableCommandsPacketDisassembler.
	 */
	public function testOldCommandoBeforeCurrentCommando() : void{
		$packet = self::commandList(ProtocolInfo::CURRENT_PROTOCOL);
		$packet->commandData["faction"]->overloads = self::commandoOverloads();
		$packet->softEnums = [new CommandEnum("players", ["Steve", "Alex"])];

		$disassembled = AvailableCommandsPacketDisassembler::disassemble($packet);
		$again = AvailableCommandsPacketAssembler::assemble($disassembled->commandData, [], array_values($disassembled->unusedSoftEnums));
		self::assertClientSees(self::commandList(ProtocolInfo::CURRENT_PROTOCOL, ["faction" => self::currentOverloads(ProtocolInfo::CURRENT_PROTOCOL)], [new CommandSoftEnum("players", ["Steve", "Alex"])]), self::send($again, ProtocolInfo::CURRENT_PROTOCOL), ProtocolInfo::CURRENT_PROTOCOL);
	}

	/**
	 * Some plugins keep the packet and send it to all players again.
	 */
	public function testOneEditedPacketForPlayersWithDifferentVersions() : void{
		$packet = self::commandList(ProtocolInfo::CURRENT_PROTOCOL);
		$packet->commandData["faction"]->overloads = self::commandoOverloads();
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$faction = AvailableCommandsPacketDisassembler::disassemble(self::send($packet, $protocolId))->commandData[1];
			self::assertSame("faction", $faction->getName());
			self::assertSame(
				array_map(fn(int $type) => AvailableCommandsPacket::convertArg($protocolId, $type), array_values(self::ARGUMENT_TYPES)),
				array_map(fn(CommandParameter $parameter) => $parameter->paramType, $faction->getOverloads()[2]->getParameters()),
				"protocol $protocolId"
			);
		}
	}

	/**
	 * HideCommands removes commands by name; LunarRanks and ChatThin change the texts.
	 */
	public function testCommandsAreFoundByNameAndCanBeChanged() : void{
		SendOnlySession::listen($this->plugin, function(DataPacketSendEvent $event) : void{
			foreach($event->getPackets() as $packet){
				if($packet instanceof AvailableCommandsPacket){
					$packet->commandData = array_diff_key($packet->commandData, ["stop" => true]);
					$packet->commandData["list"]->name = "players";
					$packet->commandData["list"]->description = "new text";
					$packet->commandData["list"]->flags = 1;
					$packet->commandData["list"]->overloads = [];
				}
			}
		});
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$commands = AvailableCommandsPacketDisassembler::disassemble(self::send(self::commandList($protocolId), $protocolId))->commandData;
			self::assertSame(["faction", "eco", "players"], array_map(fn(CommandData $command) => $command->getName(), $commands));
			self::assertSame("new text", $commands[2]->getDescription());
			self::assertSame(1, $commands[2]->getFlags());
			self::assertCount(0, $commands[2]->getOverloads());
		}
	}

	/**
	 * PocketMine-MP kept soft enums in the same class.
	 */
	public function testSoftCommandEnumInAParameter() : void{
		$packet = self::commandList(ProtocolInfo::CURRENT_PROTOCOL);
		$players = new CommandEnum("players", ["1", "2"], true);
		$packet->commandData["faction"]->overloads = [new CommandOverload(false, [CommandParameter::enum("player", $players, 0)])];
		$packet->softEnums = [new CommandEnum("other", ["x"]), $players];

		$parameter = AvailableCommandsPacketDisassembler::disassemble(self::send($packet, ProtocolInfo::CURRENT_PROTOCOL))->commandData[1]->getOverloads()[0]->getParameters()[0];
		self::assertEquals(new CommandSoftEnum("players", ["1", "2"]), $parameter->enum);
	}

	/**
	 * Old copies of Commando replace the whole list of soft enums, but other plugins' parameters still refer to it.
	 *
	 * @phpstan-return \Generator<string, array{list<CommandEnum>}, void, void>
	 */
	public static function replacedSoftEnumsProvider() : \Generator{
		yield "empty" => [[]];
		yield "one other" => [[new CommandEnum("other", ["x"])]];
		yield "same names in another order" => [[new CommandEnum("arenas", ["a", "b"]), new CommandEnum("other", ["x"]), new CommandEnum("players", ["Steve"])]];
	}

	/**
	 * @dataProvider replacedSoftEnumsProvider
	 * @param CommandEnum[] $softEnums
	 * @phpstan-param list<CommandEnum> $softEnums
	 */
	public function testSoftEnumsOfOtherPluginsAreKept(array $softEnums) : void{
		$players = new CommandSoftEnum("players", ["Steve"]);
		$arenas = new CommandSoftEnum("arenas", ["a", "b"]);
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocolId){
			$packet = self::commandList($protocolId, ["eco" => [new CommandOverload(false, [CommandParameter::softEnum("player", $players, 0), CommandParameter::softEnum("arena", $arenas, 0)])]]);
			$packet->softEnums = $softEnums;
			$parameters = AvailableCommandsPacketDisassembler::disassemble(self::send($packet, $protocolId))->commandData[2]->getOverloads()[0]->getParameters();
			self::assertEquals([$players, $arenas], [$parameters[0]->enum, $parameters[1]->enum], "protocol $protocolId");
		}
	}

	/**
	 * Commando gives the keys to CommandMap::getCommand(), which is case-sensitive.
	 */
	public function testCommandsAreKeyedByLabel() : void{
		$commandMap = (new \ReflectionClass(SimpleCommandMap::class))->newInstanceWithoutConstructor();
		foreach(["SkyBlock" => ["sb"], "Warp" => ["w"], "warp" => ["warps"]] as $label => $aliases){
			$commandMap->register("test", new class($label, "description of $label", null, $aliases) extends Command{
				public function getPermissions() : array{
					return ["test"]; //the command map requires one
				}

				public function testPermissionSilent(CommandSender $target, ?string $permission = null) : bool{
					return true;
				}

				public function execute(CommandSender $sender, string $commandLabel, array $args) : void{
					//NOOP
				}
			});
		}
		$server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(Server::class, "commandMap"))->setValue($server, $commandMap);
		$player = self::createStub(Player::class);
		(new \ReflectionProperty(Player::class, "closed"))->setValue($player, true); //used by its destructor
		(new \ReflectionProperty(Player::class, "logger"))->setValue($player, self::createStub(\Logger::class));
		$session = SendOnlySession::create(ProtocolInfo::CURRENT_PROTOCOL);
		(new \ReflectionProperty(NetworkSession::class, "server"))->setValue($session, $server);
		(new \ReflectionProperty(NetworkSession::class, "player"))->setValue($session, $player);

		$found = [];
		SendOnlySession::listen($this->plugin, function(DataPacketSendEvent $event) use (&$found, $commandMap) : void{
			foreach($event->getPackets() as $packet){
				if($packet instanceof AvailableCommandsPacket){
					foreach(Utils::stringifyKeys($packet->commandData) as $key => $command){
						$found[$key] = [$command->name, $commandMap->getCommand($key)?->getLabel()];
					}
				}
			}
		});
		$session->syncAvailableCommands();
		self::assertSame(["SkyBlock" => ["skyblock", "SkyBlock"], "Warp" => ["warp", "Warp"], "warp" => ["warp", "warp"]], $found);

		$received = new AvailableCommandsPacket();
		$received->decode(new ByteBufferReader(SendOnlySession::takeSent($session)[0]), ProtocolInfo::CURRENT_PROTOCOL);
		self::assertSame(
			["description of SkyBlock", "description of Warp", "description of warp"],
			array_map(fn(CommandData $command) => $command->getDescription(), AvailableCommandsPacketDisassembler::disassemble($received)->commandData)
		);
	}
}
