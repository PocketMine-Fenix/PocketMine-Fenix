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

namespace pocketmine\fenix\multiversion;

use PHPUnit\Framework\TestCase;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\fenix\multiversion\fixture\KnownProtocols;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\utils\Utils;
use function array_slice;
use function count;
use function getenv;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;

/**
 * Per protocol: every block state the server registers must translate to a network ID that exists in that
 * protocol's palette (the documented fallback, info_update, is allowed for blocks the version does not know),
 * and every registered item must survive core -> network -> core (or come back as the fallback item).
 */
final class TranslationSanityTest extends TestCase{

	public static function setUpBeforeClass() : void{
		//one TypeConverter per protocol keeps a full block palette and item dictionary in memory
		$limit = ini_get("memory_limit");
		if($limit !== false && $limit !== "-1"){
			ini_set("memory_limit", "2G");
		}
	}

	/**
	 * @phpstan-return \Generator<string, array{int}, void, void>
	 */
	public static function protocolProvider() : \Generator{
		foreach(KnownProtocols::all() as $protocolId){
			yield "protocol $protocolId" => [$protocolId];
		}
	}

	/**
	 * @return Item[]
	 * @phpstan-return array<string, Item>
	 */
	private static function registeredItems() : array{
		$items = [];
		foreach(Utils::stringifyKeys(VanillaItems::getAll()) as $name => $item){
			$items["item:$name"] = $item;
		}
		foreach(Utils::stringifyKeys(VanillaBlocks::getAll()) as $name => $block){
			$item = $block->asItem();
			if(!$item->isNull()){
				$items["block:$name"] = $item;
			}
		}
		return $items;
	}

	/**
	 * @dataProvider protocolProvider
	 */
	public function testEveryBlockStateTranslates(int $protocolId) : void{
		$translator = TypeConverter::getInstance($protocolId)->getBlockTranslator();
		$dictionary = $translator->getBlockStateDictionary();
		$fallbackId = $dictionary->lookupStateIdFromData($translator->getFallbackStateData());
		self::assertNotNull($fallbackId, "fallback block state is missing from the palette of protocol $protocolId");

		$errors = [];
		foreach(RuntimeBlockStateRegistry::getInstance()->getAllKnownStates() as $stateId => $block){
			try{
				$networkId = $translator->internalIdToNetworkId($stateId);
			}catch(\Throwable $e){
				$errors[] = $block->getName() . " (state $stateId): " . $e->getMessage();
				continue;
			}
			if($dictionary->generateDataFromStateId($networkId) === null){
				$errors[] = $block->getName() . " (state $stateId): network ID $networkId is not in the palette";
			}
		}
		self::assertSame([], $errors, "block states failing to translate for protocol $protocolId:\n" . implode("\n", array_slice($errors, 0, 50)));
	}

	/**
	 * On the newest protocol nothing but the fallback block itself may fall back.
	 */
	public function testNewestProtocolHasNoBlockFallbacks() : void{
		$translator = TypeConverter::getInstance(ProtocolInfo::CURRENT_PROTOCOL)->getBlockTranslator();
		$fallbackId = $translator->getBlockStateDictionary()->lookupStateIdFromData($translator->getFallbackStateData());
		$infoUpdateTypeId = VanillaBlocks::INFO_UPDATE()->getTypeId();

		$fallbacks = [];
		foreach(RuntimeBlockStateRegistry::getInstance()->getAllKnownStates() as $stateId => $block){
			if($block->getTypeId() !== $infoUpdateTypeId && $translator->internalIdToNetworkId($stateId) === $fallbackId){
				$fallbacks[] = $block->getName();
			}
		}
		self::assertSame([], $fallbacks, "blocks shown as the fallback block to the newest client");
	}

	/**
	 * Adding a newer protocol must never lose blocks: a state that has a real mapping on some protocol must
	 * keep a real mapping on every newer protocol.
	 */
	public function testBlockSupportNeverRegressesInNewerProtocols() : void{
		$protocols = KnownProtocols::all();
		$states = RuntimeBlockStateRegistry::getInstance()->getAllKnownStates();

		$supportedBefore = null;
		$previousProtocol = null;
		foreach($protocols as $protocolId){
			$translator = TypeConverter::getInstance($protocolId)->getBlockTranslator();
			$fallbackId = $translator->getBlockStateDictionary()->lookupStateIdFromData($translator->getFallbackStateData());
			$supported = [];
			$lost = [];
			foreach($states as $stateId => $block){
				$isSupported = $translator->internalIdToNetworkId($stateId) !== $fallbackId;
				if($isSupported){
					$supported[$stateId] = true;
				}elseif($supportedBefore !== null && isset($supportedBefore[$stateId])){
					$lost[] = $block->getName() . " (state $stateId)";
				}
			}
			self::assertSame([], $lost, "protocol $protocolId shows the fallback block for states that protocol $previousProtocol supports:\n" . implode("\n", array_slice($lost, 0, 50)));
			$supportedBefore = $supported;
			$previousProtocol = $protocolId;
		}
	}

	/**
	 * @dataProvider protocolProvider
	 */
	public function testEveryItemSurvivesNetworkRoundTrip(int $protocolId) : void{
		$converter = TypeConverter::getInstance($protocolId);
		$fallback = VanillaBlocks::INFO_UPDATE()->asItem();

		$failures = [];
		$known = [];
		$stale = [];
		foreach(Utils::stringifyKeys(self::registeredItems()) as $name => $item){
			$knownThrow = isset(KnownTranslationBugs::ITEM_NOT_A_BLOCKITEM[$name]) && $protocolId <= KnownTranslationBugs::ITEM_NOT_A_BLOCKITEM[$name];
			$knownWrong = in_array($name, KnownTranslationBugs::WRONG_ITEM_ALL_PROTOCOLS, true);

			try{
				$net = $converter->coreItemStackToNet($item);
			}catch(\Throwable $e){
				$failures[] = "$name: coreItemStackToNet() threw " . $e->getMessage();
				continue;
			}
			try{
				$back = $converter->netItemStackToCore($net);
			}catch(\Throwable $e){
				if($knownThrow){
					$known[KnownTranslationBugs::ITEM_NOT_A_BLOCKITEM_REASON][] = $name;
				}else{
					$failures[] = "$name: netItemStackToCore() threw " . $e->getMessage();
				}
				continue;
			}
			if($knownThrow){
				$stale[] = $name;
			}

			if($back->equals($item, true, false) || $back->equals($fallback, true, false)){
				if($knownWrong){
					$stale[] = $name;
				}
				continue;
			}
			if($knownWrong){
				$known[KnownTranslationBugs::OMINOUS_BANNER_REASON][] = $name;
			}else{
				$failures[] = "$name: came back as " . $back->getVanillaName() . " (neither the same item nor the fallback item)";
			}
		}

		self::assertSame([], $failures, "items failing core -> network -> core for protocol $protocolId:\n" . implode("\n", $failures));

		if(count($stale) > 0 && getenv("MULTIVERSION_STRICT_KNOWN_BUGS") === "1"){
			self::fail("KnownTranslationBugs entries no longer reproduce on protocol $protocolId: " . implode(", ", $stale));
		}
		if(count($known) > 0){
			$lines = [];
			foreach($known as $reason => $names){
				$lines[] = "KNOWN BUG (" . count($names) . " items): $reason\n  " . implode(", ", $names);
			}
			self::markTestIncomplete("protocol $protocolId:\n" . implode("\n", $lines));
		}
	}
}
