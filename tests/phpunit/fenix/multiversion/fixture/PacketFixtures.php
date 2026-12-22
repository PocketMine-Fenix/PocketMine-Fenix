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

namespace pocketmine\fenix\multiversion\fixture;

use pocketmine\color\Color;
use pocketmine\math\Vector2;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\Tag;
use pocketmine\network\mcpe\protocol\BiomeDefinitionListPacket;
use pocketmine\network\mcpe\protocol\ClientboundDebugRendererPacket;
use pocketmine\network\mcpe\protocol\ClientboundMapItemDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundUpdateSoundDataPacket;
use pocketmine\network\mcpe\protocol\ClientMovementPredictionSyncPacket;
use pocketmine\network\mcpe\protocol\CommandOutputPacket;
use pocketmine\network\mcpe\protocol\CraftingDataPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\DimensionDataPacket;
use pocketmine\network\mcpe\protocol\InventorySlotPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\PlayerLocationPacket;
use pocketmine\network\mcpe\protocol\PrimitiveShapesPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\BitSet;
use pocketmine\network\mcpe\protocol\SetScorePacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\command\CommandOriginData;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use pocketmine\network\mcpe\protocol\types\command\raw\CommandOverloadRawData;
use pocketmine\network\mcpe\protocol\types\DimensionNameIds;
use pocketmine\network\mcpe\protocol\types\inventory\FullContainerName;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\MapImage;
use pocketmine\network\mcpe\protocol\types\MapTrackedObject;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;
use pocketmine\network\mcpe\protocol\types\PlayerLocationType;
use pocketmine\network\mcpe\protocol\types\PlayerMovementSettings;
use pocketmine\network\mcpe\protocol\types\PlayMode;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntry;
use pocketmine\network\mcpe\protocol\types\ServerAuthMovementMode;
use pocketmine\network\mcpe\protocol\types\shape\PrimitiveShapeType;
use pocketmine\network\mcpe\protocol\types\skin\SkinImage;
use pocketmine\network\mcpe\protocol\types\sound\SoundDataEvent;
use pocketmine\network\mcpe\protocol\VirtualContainerClosePacket;
use pocketmine\network\mcpe\protocol\VirtualContainerOpenPacket;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use function array_key_first;
use function class_exists;
use function count;
use function dirname;
use function in_array;
use function interface_exists;
use function is_array;
use function is_dir;
use function max;
use function sort;
use function str_replace;
use function strlen;
use function substr;
use const SORT_STRING;

/**
 * Produces representative packet instances for the multiversion round-trip test.
 *
 * Every packet in the pool is built generically by {@see ValueFactory}. This class only holds the
 * knowledge reflection cannot infer:
 *  - factories for value types with invariants (skin images must be width*height*4 bytes, ...);
 *  - overrides for "enum-like" strings / ints that are validated on encode or decode;
 *  - per-packet tweaks for cross-field invariants (presence flags in bitsets, legacy vs new layouts).
 *
 * Abstract / interface types are resolved automatically: every concrete subclass in the protocol
 * library is discovered and registered, and the "variant" index cycles through them, so a newly added
 * payload subtype is covered without touching this file.
 */
final class PacketFixtures{

	private static ?ValueFactory $factory = null;

	/**
	 * @var \Closure[]|null
	 * @phpstan-var array<class-string<DataPacket>, \Closure(DataPacket $packet, int $protocolId, int $mode, ValueFactory $factory) : void>|null
	 */
	private static ?array $tweaks = null;

	/** @phpstan-var array<string, int> */
	private static array $variantCounts = [];

	public static function valueFactory() : ValueFactory{
		if(self::$factory !== null){
			return self::$factory;
		}
		$f = new ValueFactory();

		$f->registerClassFactory(Vector3::class, fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? new Vector3(0, 0, 0) : new Vector3(1.5, -2.0, 3.25));
		$f->registerClassFactory(Vector2::class, fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? new Vector2(0, 0) : new Vector2(1.5, -2.0));
		$f->registerClassFactory(UuidInterface::class, fn(int $mode) => Uuid::fromString($mode === ValueFactory::MODE_ZERO ? "00000000-0000-0000-0000-000000000000" : "0f1e2d3c-4b5a-4978-8796-a5b4c3d2e1f0"));
		$f->registerClassFactory(CompoundTag::class, fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? new CompoundTag() : CompoundTag::create()->setString("fenix", "test")->setInt("n", 7));
		$f->registerClassFactory(Tag::class, fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? new CompoundTag() : CompoundTag::create()->setString("fenix", "test"));
		$f->registerClassFactory(CacheableNbt::class, fn(int $mode) => new CacheableNbt($mode === ValueFactory::MODE_ZERO ? new CompoundTag() : CompoundTag::create()->setString("fenix", "test")));
		$f->registerClassFactory(Color::class, fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? new Color(0, 0, 0, 0) : new Color(10, 20, 30, 255));
		//image buffers must be exactly width * height * 4 bytes
		$f->registerClassFactory(SkinImage::class, fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? new SkinImage(0, 0, "") : new SkinImage(1, 1, "\x01\x02\x03\x04"));
		$f->registerClassFactory(MapImage::class, fn(int $mode) => new MapImage([[new Color(1, 2, 3, 255)]]));
		$f->registerClassFactory(PlayerMovementSettings::class, fn(int $mode) => new PlayerMovementSettings(ServerAuthMovementMode::SERVER_AUTHORITATIVE_V3, $mode === ValueFactory::MODE_ZERO ? 0 : 40, $mode !== ValueFactory::MODE_ZERO));
		$f->registerClassFactory(FullContainerName::class, fn(int $mode) => new FullContainerName($mode === ValueFactory::MODE_ZERO ? 0 : 12, $mode === ValueFactory::MODE_ZERO ? null : 3));

		//string-typed enums: the encoder maps names to wire IDs and rejects anything else
		$f->registerValueOverride("CommandOriginData::type", fn() => CommandOriginData::ORIGIN_PLAYER);
		$f->registerValueOverride("CommandData::permission", fn() => "any");
		$f->registerValueOverride("CommandRawData::permission", fn() => "any");
		$f->registerValueOverride("*::easeType", fn() => "linear");
		$f->registerValueOverride("CommandOutputPacket::outputType", fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? CommandOutputPacket::TYPE_LAST : CommandOutputPacket::TYPE_ALL);
		//the wire type ID of a furnace recipe is derived from this field; anything else decodes as another recipe kind
		$f->registerValueOverride("FurnaceRecipe::typeId", fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? CraftingDataPacket::ENTRY_FURNACE : CraftingDataPacket::ENTRY_FURNACE_DATA);
		$f->registerValueOverride("ClientboundDebugRendererPacket::type", fn(int $mode) => $mode === ValueFactory::MODE_ZERO ? ClientboundDebugRendererPacket::TYPE_CLEAR : ClientboundDebugRendererPacket::TYPE_ADD_CUBE);
		//photo names are validated as "<uuid>.jpeg" on decode
		$f->registerValueOverride("PhotoTransferPacket::photoName", fn() => "0f1e2d3c-4b5a-4978-8796-a5b4c3d2e1f0.jpeg");
		$f->registerValueOverride("PhotoTransferPacket::newPhotoName", fn() => "0f1e2d3c-4b5a-4978-8796-a5b4c3d2e1f0.jpeg");

		//a random UUID when not given; the bytes must be the same on every run (PacketBytesTest)
		$f->registerValueOverride("SkinData::fullSkinId", fn() => "fenix");

		//fields that our copies of these classes change for old plugins (build/codegen/fenix-protocol-copies.php): fill them as
		//in the library
		$f->registerValueOverride("SetScorePacket::type", fn() => null);
		$rich = fn(string $class) => fn(int $mode, ValueFactory $factory) => $mode === ValueFactory::MODE_RICH ? [$factory->forClass($class, $mode, $class)] : [];
		$f->registerValueOverride("AvailableCommandsPacket::softEnums", $rich(CommandSoftEnum::class));
		$f->registerValueOverride("AvailableCommandsPacket::originalSoftEnums", $rich(CommandSoftEnum::class));
		$f->registerValueOverride("CommandRawData::overloads", $rich(CommandOverloadRawData::class));

		self::registerImplementations($f);

		return self::$factory = $f;
	}

	/**
	 * Discovers every concrete implementation of every abstract class / interface declared in the
	 * protocol library, so polymorphic fields can be filled with each of them in turn.
	 */
	private static function registerImplementations(ValueFactory $f) : void{
		$base = new \ReflectionClass(ProtocolInfo::class); //not DataPacket: it is in generated/, see build/codegen/fenix-protocol-copies.php
		$srcDir = dirname((string) $base->getFileName());
		$namespace = $base->getNamespaceName();

		$classes = [];
		/** @var \SplFileInfo $file */
		foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS)) as $file){
			if($file->getExtension() !== "php"){
				continue;
			}
			$relative = substr($file->getPathname(), strlen($srcDir) + 1, -4);
			$class = $namespace . "\\" . str_replace(["/", "\\"], "\\", $relative);
			if(!is_dir($file->getPathname()) && (class_exists($class) || interface_exists($class))){
				$classes[] = $class;
			}
		}

		//directory iteration order differs between platforms; variants must mean the same thing everywhere
		sort($classes, SORT_STRING);

		$implementations = [];
		foreach($classes as $class){
			$reflect = new \ReflectionClass($class);
			if($reflect->isAbstract() || $reflect->isInterface() || $reflect->isEnum() || $reflect->isSubclassOf(DataPacket::class)){
				continue;
			}
			foreach($classes as $candidate){
				$candidateReflect = new \ReflectionClass($candidate);
				if(($candidateReflect->isAbstract() || $candidateReflect->isInterface()) && $reflect->isSubclassOf($candidate)){
					$implementations[$candidate][] = $class;
				}
			}
		}
		foreach($implementations as $abstract => $list){
			$f->registerImplementations($abstract, $list);
		}
	}

	/**
	 * @phpstan-return array<class-string<DataPacket>, \Closure(DataPacket $packet, int $protocolId, int $mode, ValueFactory $factory) : void>
	 */
	private static function tweaks() : array{
		return self::$tweaks ??= [
			//the encoder refuses to write a null container name, even for protocols that do not carry it
			InventorySlotPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				/** @var InventorySlotPacket $pk */
				$pk->containerName ??= new FullContainerName(0);
			},

			//< 1.21.80 carries a single legacy NBT blob, newer protocols carry definition lists
			BiomeDefinitionListPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				if($protocolId < ProtocolInfo::PROTOCOL_1_21_80){
					ValueFactory::setProperty($pk, "legacyDefinitions", new CacheableNbt(CompoundTag::create()->setTag("plains", CompoundTag::create()->setFloat("temperature", 0.8))));
				}else{
					ValueFactory::setProperty($pk, "definitionData", ValueFactory::getProperty($pk, "definitionData") ?? []);
					ValueFactory::setProperty($pk, "strings", ValueFactory::getProperty($pk, "strings") ?? []);
				}
			},

			ClientboundDebugRendererPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				if(ValueFactory::getProperty($pk, "type") === ClientboundDebugRendererPacket::TYPE_CLEAR){
					ValueFactory::setProperty($pk, "data", null);
				}
			},

			PlayerLocationPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				if(ValueFactory::getProperty($pk, "type") === PlayerLocationType::PLAYER_LOCATION_COORDINATES){
					ValueFactory::setProperty($pk, "position", ValueFactory::getProperty($pk, "position") ?? new Vector3(0, 0, 0));
				}else{
					ValueFactory::setProperty($pk, "position", null);
				}
			},

			ClientMovementPredictionSyncPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				$flags = new BitSet(ClientMovementPredictionSyncPacket::FLAG_LENGTH);
				if($mode !== ValueFactory::MODE_ZERO){
					//only flags that exist in every supported protocol (older ones carry fewer flags)
					$flags->set(0, true);
					$flags->set(100, true);
				}
				ValueFactory::setProperty($pk, "flags", $flags);
			},

			//presence of optional sections is driven by input flags for protocols < 1.26.40
			PlayerAuthInputPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				$flags = new BitSet(PlayerAuthInputFlags::NUMBER_OF_FLAGS);
				$flags->set(PlayerAuthInputFlags::PERFORM_ITEM_INTERACTION, ValueFactory::getProperty($pk, "itemInteractionData") !== null);
				$flags->set(PlayerAuthInputFlags::PERFORM_ITEM_STACK_REQUEST, ValueFactory::getProperty($pk, "itemStackRequest") !== null);
				$flags->set(PlayerAuthInputFlags::PERFORM_BLOCK_ACTIONS, ValueFactory::getProperty($pk, "blockActions") !== null);
				$flags->set(PlayerAuthInputFlags::IN_CLIENT_PREDICTED_VEHICLE, ValueFactory::getProperty($pk, "vehicleInfo") !== null && $protocolId >= ProtocolInfo::PROTOCOL_1_20_60);
				if($protocolId < ProtocolInfo::PROTOCOL_1_20_60){
					ValueFactory::setProperty($pk, "vehicleInfo", null);
				}
				ValueFactory::setProperty($pk, "inputFlags", $flags);
				if(ValueFactory::getProperty($pk, "playMode") === PlayMode::VR){
					ValueFactory::setProperty($pk, "vrGazeDirection", new Vector3(0, 1, 0));
				}
			},

			//the shape type must agree with the payload kind; protocols < 1.21.120 only know a few legacy payloads
			PrimitiveShapesPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				$legacy = [PrimitiveShapeType::LINE, PrimitiveShapeType::BOX, PrimitiveShapeType::SPHERE];
				if(!$pk instanceof PrimitiveShapesPacket){
					return;
				}
				foreach($pk->getShapes() as $shape){
					$payload = $shape->getPayload();
					if($payload === null){
						continue;
					}
					$matching = null;
					foreach(PrimitiveShapeType::cases() as $case){
						if($case->getPayloadType() === $payload->getTypeId()){
							$matching = $case;
							break;
						}
					}
					if($protocolId < ProtocolInfo::PROTOCOL_1_21_120 && !in_array($matching, $legacy, true)){
						ValueFactory::setProperty($shape, "payload", null);
					}else{
						ValueFactory::setProperty($shape, "type", $matching);
					}
				}
			},

			//every entry kind needs its own identifying field; set them all (unused ones are simply not written)
			SetScorePacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				$entries = ValueFactory::getProperty($pk, "entries");
				foreach(is_array($entries) ? $entries : [] as $entry){
					if($entry instanceof ScorePacketEntry){
						$entry->objectiveName ??= "fenix";
						$entry->actorUniqueId ??= 1;
						$entry->customName ??= "fenix";
					}
				}
			},

			//only the three vanilla dimensions may be defined on protocols <= 1.26.30
			DimensionDataPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				$definitions = ValueFactory::getProperty($pk, "definitions");
				if(is_array($definitions) && count($definitions) > 0){
					$first = $definitions[array_key_first($definitions)];
					ValueFactory::setProperty($pk, "definitions", [DimensionNameIds::OVERWORLD => $first]);
				}
			},

			//tracked block objects need a position
			ClientboundMapItemDataPacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				if(!$pk instanceof ClientboundMapItemDataPacket){
					return;
				}
				foreach($pk->trackedEntities ?? [] as $object){
					if($object->type === MapTrackedObject::TYPE_BLOCK){
						$object->blockPosition ??= new BlockPosition(1, 2, 3);
					}else{
						$object->actorUniqueId ??= 1;
					}
				}
			},

			//>= 1.26.40 requires the structured sound event
			ClientboundUpdateSoundDataPacket::class => function(DataPacket $pk, int $protocolId, int $mode, ValueFactory $factory) : void{
				if(ValueFactory::getProperty($pk, "event") === null){
					ValueFactory::setProperty($pk, "event", $factory->forClass(SoundDataEvent::class, ValueFactory::MODE_SAMPLE, "ClientboundUpdateSoundDataPacket::\$event"));
				}
			},

			//session IDs start at 1: both directions reject 0
			VirtualContainerClosePacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				if(ValueFactory::getProperty($pk, "sessionId") === 0){
					ValueFactory::setProperty($pk, "sessionId", 1);
				}
			},

			//a virtual container has at least one slot (encode and decode reject an empty list)
			VirtualContainerOpenPacket::class => function(DataPacket $pk, int $protocolId, int $mode, ValueFactory $factory) : void{
				if(ValueFactory::getProperty($pk, "slots") === []){
					ValueFactory::setProperty($pk, "slots", [$factory->forClass(ItemStackWrapper::class, $mode, "VirtualContainerOpenPacket::\$slots")]);
				}
			},

			StartGamePacket::class => function(DataPacket $pk, int $protocolId, int $mode) : void{
				//the 1.21.50- item table is the only part of the payload that depends on array contents
				ValueFactory::setProperty($pk, "itemTable", []);
			},
		];
	}

	/**
	 * Builds a packet instance for the given protocol.
	 *
	 * @phpstan-param class-string<DataPacket> $class
	 * @throws UnsupportedTypeException
	 */
	public static function build(string $class, int $protocolId, int $mode, int $variant = 0) : DataPacket{
		$factory = self::valueFactory();
		$factory->setVariant($variant);
		$factory->resetTouchedAbstracts();
		$packet = (new \ReflectionClass($class))->newInstance();
		$factory->fillProperties($packet, $mode, 0, $mode !== ValueFactory::MODE_ZERO);
		$tweak = self::tweaks()[$class] ?? null;
		if($tweak !== null){
			$tweak($packet, $protocolId, $mode, $factory);
		}
		return $packet;
	}

	/**
	 * Number of variants worth testing for a packet: the largest number of implementations among the
	 * polymorphic types reached while building it.
	 *
	 * @phpstan-param class-string<DataPacket> $class
	 */
	public static function variantCount(string $class) : int{
		if(isset(self::$variantCounts[$class])){
			return self::$variantCounts[$class];
		}
		$factory = self::valueFactory();
		$count = 1;
		foreach([ValueFactory::MODE_SAMPLE, ValueFactory::MODE_RICH] as $mode){
			try{
				self::build($class, ProtocolInfo::CURRENT_PROTOCOL, $mode, 0);
			}catch(\Throwable){
				continue;
			}
			foreach($factory->getTouchedAbstracts() as $abstract){
				$count = max($count, count($factory->getImplementations($abstract)));
			}
		}
		return self::$variantCounts[$class] = $count;
	}
}
