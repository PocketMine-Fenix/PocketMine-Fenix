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

use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\types\command\CommandEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandOverload;
use pocketmine\network\mcpe\protocol\types\command\CommandParameter;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use pocketmine\network\mcpe\protocol\types\command\ConstrainedEnumValue;
use pocketmine\network\mcpe\protocol\types\command\raw\CommandEnumConstraintRawData;
use pocketmine\network\mcpe\protocol\types\command\raw\CommandEnumRawData;
use pocketmine\network\mcpe\protocol\types\command\raw\CommandOverloadRawData;
use pocketmine\network\mcpe\protocol\types\command\raw\CommandParameterRawData;
use pocketmine\utils\Utils;
use function array_map;
use function array_values;
use function count;
use function spl_object_id;

/**
 * Lets plugins edit the command list the way PocketMine-MP plugins did until the end of 2025: in DataPacketSendEvent they
 * assign CommandOverload objects to $packet->commandData["name"]->overloads and CommandEnum objects to
 * $packet->softEnums. The packet now needs tables of numbers instead, so these objects are translated when it is encoded.
 *
 * Called by the adjusted copies of AvailableCommandsPacket and AvailableCommandsPacketDisassembler, see
 * build/codegen/fenix-protocol-copies.php. Delete it together with CommandEnum.
 */
final class LegacyCommandList{
	/**
	 * @var int[]
	 * @phpstan-var array<int|string, int>
	 */
	private array $enumValueIndexes = [];
	/**
	 * @var int[] spl_object_id => index
	 * @phpstan-var array<int, int>
	 */
	private array $enumIndexes = [];
	/**
	 * @var int[] name => index
	 * @phpstan-var array<int|string, int>
	 */
	private array $softEnumIndexes = [];

	/**
	 * @param AvailableCommandsPacket $packet a copy, which will be changed
	 */
	private function __construct(
		private AvailableCommandsPacket $packet,
		private ?int $protocolId
	){}

	/**
	 * Returns the same packet if there is nothing to translate, otherwise a translated copy. The packet itself is not
	 * changed, because it may be edited again by another plugin, or sent to players with other versions.
	 *
	 * @param int|null $protocolId version the packet is encoded for, null if not known yet
	 */
	public static function compile(AvailableCommandsPacket $packet, ?int $protocolId) : AvailableCommandsPacket{
		if(!self::hasLegacyParts($packet)){
			return $packet;
		}
		$compiled = clone $packet;
		(new self($compiled, $protocolId))->translate();
		return $compiled;
	}

	private static function hasLegacyParts(AvailableCommandsPacket $packet) : bool{
		if($packet->softEnums !== $packet->originalSoftEnums){
			return true;
		}
		foreach($packet->softEnums as $softEnum){
			if($softEnum instanceof CommandEnum){
				return true;
			}
		}
		foreach($packet->commandData as $command){
			foreach($command->overloads as $overload){
				if($overload instanceof CommandOverload){
					return true;
				}
			}
		}
		return false;
	}

	private function translate() : void{
		$this->packet->softEnums = array_values(array_map(self::toSoftEnum(...), $this->packet->softEnums));
		foreach($this->packet->softEnums as $index => $softEnum){
			$this->softEnumIndexes[$softEnum->getName()] ??= $index;
		}
		foreach($this->packet->enumValues as $index => $value){
			$this->enumValueIndexes[$value] ??= $index;
		}

		foreach(Utils::promoteKeys($this->packet->commandData) as $key => $command){
			$command = clone $command;
			$command->overloads = array_map(
				fn(CommandOverload|CommandOverloadRawData $overload) => $overload instanceof CommandOverload ?
					new CommandOverloadRawData($overload->isChaining(), array_values(array_map($this->translateParameter(...), $overload->getParameters()))) :
					$this->keepSoftEnums($overload),
				$command->overloads
			);
			$this->packet->commandData[$key] = $command;
		}
		$this->packet->originalSoftEnums = $this->packet->softEnums;
	}

	/**
	 * Raw overloads refer to soft enums by number, but old copies of Commando replace the whole list. On PocketMine-MP
	 * the enum was part of the parameter, so enums still in use were not lost.
	 */
	private function keepSoftEnums(CommandOverloadRawData $overload) : CommandOverloadRawData{
		return new CommandOverloadRawData($overload->isChaining(), array_map(function(CommandParameterRawData $parameter) : CommandParameterRawData{
			$type = $parameter->getTypeInfo();
			if(($type & AvailableCommandsPacket::ARG_FLAG_SOFT_ENUM) === 0){
				return $parameter;
			}
			$index = $type & (AvailableCommandsPacket::ARG_FLAG_VALID - 1);
			$enum = $this->packet->originalSoftEnums[$index] ?? null;
			if($enum === null || $enum === ($this->packet->softEnums[$index] ?? null)){
				return $parameter;
			}
			return new CommandParameterRawData($parameter->getName(), ($type & ~(AvailableCommandsPacket::ARG_FLAG_VALID - 1)) | $this->addSoftEnum($enum), $parameter->isOptional(), $parameter->getFlags());
		}, $overload->getParameters()));
	}

	private static function toSoftEnum(CommandEnum|CommandSoftEnum $enum) : CommandSoftEnum{
		return $enum instanceof CommandSoftEnum ? $enum : new CommandSoftEnum($enum->getName(), array_map(
			fn(ConstrainedEnumValue|string $value) => $value instanceof ConstrainedEnumValue ? $value->getValue() : $value,
			$enum->getValues()
		));
	}

	private function translateParameter(CommandParameter $parameter) : CommandParameterRawData{
		$enum = $parameter->enum;
		if($enum instanceof CommandSoftEnum || ($enum instanceof CommandEnum && $enum->isSoft())){
			$type = AvailableCommandsPacket::ARG_FLAG_VALID | AvailableCommandsPacket::ARG_FLAG_SOFT_ENUM | $this->addSoftEnum($enum);
		}elseif($enum !== null){
			$type = AvailableCommandsPacket::ARG_FLAG_VALID | AvailableCommandsPacket::ARG_FLAG_ENUM | $this->addHardEnum($enum);
		}elseif($parameter->postfix !== null){
			$type = AvailableCommandsPacket::ARG_FLAG_POSTFIX | count($this->packet->postfixes);
			$this->packet->postfixes[] = $parameter->postfix;
		}else{
			//plugins use the ARG_TYPE_* constants, which are the numbers of the newest version
			$type = $parameter->paramType & (AvailableCommandsPacket::ARG_FLAG_VALID - 1);
			$type = AvailableCommandsPacket::ARG_FLAG_VALID | ($this->protocolId !== null ? AvailableCommandsPacket::convertArg($this->protocolId, $type) : $type);
		}
		return new CommandParameterRawData($parameter->paramName, $type, $parameter->isOptional, $parameter->flags);
	}

	private function addSoftEnum(CommandEnum|CommandSoftEnum $enum) : int{
		if(!isset($this->softEnumIndexes[$enum->getName()])){
			$this->softEnumIndexes[$enum->getName()] = count($this->packet->softEnums);
			$this->packet->softEnums[] = self::toSoftEnum($enum);
		}
		return $this->softEnumIndexes[$enum->getName()];
	}

	private function addHardEnum(CommandHardEnum $enum) : int{
		$id = spl_object_id($enum);
		if(!isset($this->enumIndexes[$id])){
			$enumIndex = $this->enumIndexes[$id] = count($this->packet->enums);
			$valueIndexes = [];
			foreach($enum->getValues() as $value){
				$text = $value instanceof ConstrainedEnumValue ? $value->getValue() : $value;
				if(!isset($this->enumValueIndexes[$text])){
					$this->enumValueIndexes[$text] = count($this->packet->enumValues);
					$this->packet->enumValues[] = $text;
				}
				$valueIndexes[] = $this->enumValueIndexes[$text];
				if($value instanceof ConstrainedEnumValue){
					$this->packet->enumConstraints[] = new CommandEnumConstraintRawData($this->enumValueIndexes[$text], $enumIndex, $value->getConstraints());
				}
			}
			$this->packet->enums[] = new CommandEnumRawData($enum->getName(), $valueIndexes);
		}
		return $this->enumIndexes[$id];
	}
}
