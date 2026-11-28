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

/**
 * Baseline of real item translation bugs found by {@see TranslationSanityTest}, in code this suite does not own
 * (upstream src/network/mcpe/convert). Cases listed here are reported as incomplete instead of failing.
 *
 * Regenerate after fixing: run the suite with MULTIVERSION_STRICT_KNOWN_BUGS=1, delete the entries it reports as stale.
 */
final class KnownTranslationBugs{

	public const ITEM_NOT_A_BLOCKITEM_REASON =
		"ItemTranslator::fromNetworkId() checks the downgraded (old-version) item name against the CURRENT BlockItemIdMap " .
		"(block_id_to_item_id_map.json). Items whose name changed since that version (e.g. yellow_flower -> dandelion, " .
		"skull -> *_head, chain -> iron_chain) are not found there, so a stack the server itself just sent to that client " .
		"is rejected with TypeConversionException('Item <old id> is not a blockitem, but runtime ID <n> was provided') when " .
		"the client sends it back. The per-version block_id_to_item_id_map-<version>.json files exist but are never loaded. " .
		"Upstream bug: NetherGamesMC/PocketMine-MP src/network/mcpe/convert/ItemTranslator.php.";

	/**
	 * Registry name ("item:NAME" from VanillaItems / "block:NAME" from VanillaBlocks) => newest protocol on which
	 * coreItemStackToNet() followed by netItemStackToCore() throws. All older accepted protocols fail too.
	 *
	 * @phpstan-var array<string, int>
	 */
	public const ITEM_NOT_A_BLOCKITEM = [
		"block:ACACIA_LEAVES" => 649,
		"block:ACACIA_PLANKS" => 622,
		"block:ACACIA_SAPLING" => 662,
		"block:ACACIA_SLAB" => 649,
		"block:ACACIA_WOOD" => 649,
		"block:ALLIUM" => 662,
		"block:ANDESITE_SLAB" => 686,
		"block:AZURE_BLUET" => 662,
		"block:BIRCH_LEAVES" => 649,
		"block:BIRCH_PLANKS" => 622,
		"block:BIRCH_SAPLING" => 662,
		"block:BIRCH_SLAB" => 649,
		"block:BIRCH_WOOD" => 649,
		"block:BLUE_ORCHID" => 662,
		"block:BLUE_TORCH" => 712,
		"block:BRICK_SLAB" => 671,
		"block:CHAIN" => 827,
		"block:CHISELED_STONE_BRICKS" => 686,
		"block:COBBLESTONE_SLAB" => 671,
		"block:COMPOUND_CREATOR" => 712,
		"block:CONCRETE" => 589,
		"block:CONCRETE_POWDER" => 594,
		"block:CORAL_BLOCK" => 671,
		"block:CORAL_FAN" => 662,
		"block:CORNFLOWER" => 662,
		"block:CRACKED_STONE_BRICKS" => 686,
		"block:CUT_RED_SANDSTONE_SLAB" => 686,
		"block:CUT_SANDSTONE_SLAB" => 686,
		"block:DANDELION" => 686,
		"block:DARK_OAK_LEAVES" => 649,
		"block:DARK_OAK_PLANKS" => 622,
		"block:DARK_OAK_SAPLING" => 662,
		"block:DARK_OAK_SLAB" => 649,
		"block:DARK_OAK_WOOD" => 649,
		"block:DARK_PRISMARINE_SLAB" => 686,
		"block:DIORITE_SLAB" => 686,
		"block:DOUBLE_TALLGRASS" => 671,
		"block:DYED_SHULKER_BOX" => 589,
		"block:ELEMENT_CONSTRUCTOR" => 712,
		"block:END_STONE_BRICK_SLAB" => 686,
		"block:FAKE_WOODEN_SLAB" => 671,
		"block:FERN" => 671,
		"block:GRANITE_SLAB" => 686,
		"block:GRASS" => 649,
		"block:GREEN_TORCH" => 712,
		"block:INFESTED_CHISELED_STONE_BRICK" => 686,
		"block:INFESTED_COBBLESTONE" => 686,
		"block:INFESTED_CRACKED_STONE_BRICK" => 686,
		"block:INFESTED_MOSSY_STONE_BRICK" => 686,
		"block:INFESTED_STONE" => 686,
		"block:INFESTED_STONE_BRICK" => 686,
		"block:JUNGLE_LEAVES" => 649,
		"block:JUNGLE_PLANKS" => 622,
		"block:JUNGLE_SAPLING" => 662,
		"block:JUNGLE_SLAB" => 649,
		"block:JUNGLE_WOOD" => 649,
		"block:LAB_TABLE" => 712,
		"block:LARGE_FERN" => 671,
		"block:LIGHT" => 686,
		"block:LILAC" => 671,
		"block:LILY_OF_THE_VALLEY" => 662,
		"block:MATERIAL_REDUCER" => 712,
		"block:MOB_HEAD" => 729,
		"block:MOSSY_COBBLESTONE_SLAB" => 686,
		"block:MOSSY_STONE_BRICKS" => 686,
		"block:MOSSY_STONE_BRICK_SLAB" => 686,
		"block:NETHER_BRICK_SLAB" => 671,
		"block:OAK_LEAVES" => 649,
		"block:OAK_PLANKS" => 622,
		"block:OAK_SAPLING" => 662,
		"block:OAK_SLAB" => 649,
		"block:OAK_WOOD" => 649,
		"block:ORANGE_TULIP" => 662,
		"block:OXEYE_DAISY" => 662,
		"block:PEONY" => 671,
		"block:PINK_TULIP" => 662,
		"block:POLISHED_ANDESITE_SLAB" => 686,
		"block:POLISHED_DIORITE_SLAB" => 686,
		"block:POLISHED_GRANITE_SLAB" => 686,
		"block:POPPY" => 662,
		"block:PRISMARINE_BRICKS_SLAB" => 686,
		"block:PRISMARINE_SLAB" => 686,
		"block:PURPLE_TORCH" => 712,
		"block:PURPUR_SLAB" => 686,
		"block:QUARTZ_SLAB" => 671,
		"block:RED_NETHER_BRICK_SLAB" => 686,
		"block:RED_SANDSTONE_SLAB" => 686,
		"block:RED_TORCH" => 712,
		"block:RED_TULIP" => 662,
		"block:ROSE_BUSH" => 671,
		"block:SANDSTONE_SLAB" => 671,
		"block:SMOOTH_QUARTZ_SLAB" => 686,
		"block:SMOOTH_RED_SANDSTONE_SLAB" => 686,
		"block:SMOOTH_SANDSTONE_SLAB" => 686,
		"block:SMOOTH_STONE_SLAB" => 671,
		"block:SPRUCE_LEAVES" => 649,
		"block:SPRUCE_PLANKS" => 622,
		"block:SPRUCE_SAPLING" => 662,
		"block:SPRUCE_SLAB" => 649,
		"block:SPRUCE_WOOD" => 649,
		"block:STAINED_CLAY" => 594,
		"block:STAINED_GLASS" => 594,
		"block:STAINED_GLASS_PANE" => 594,
		"block:STAINED_HARDENED_GLASS" => 630,
		"block:STAINED_HARDENED_GLASS_PANE" => 630,
		"block:STONE_BRICKS" => 686,
		"block:STONE_BRICK_SLAB" => 671,
		"block:STONE_SLAB" => 686,
		"block:SUNFLOWER" => 671,
		"block:TALL_GRASS" => 671,
		"block:WALL_CORAL_FAN" => 662,
		"block:WHITE_TULIP" => 662,
		"item:CORAL_FAN" => 662,
	];

	public const OMINOUS_BANNER_REASON =
		"Ominous banners come back from netItemStackToCore() as a plain Banner on every protocol (including the current one): " .
		"the ominous variant is lost in the network -> core direction. Not multiversion-specific, but a real round-trip loss. " .
		"Present upstream (NetherGamesMC/PocketMine-MP).";

	/**
	 * Items that deserialize to a different item type (not the documented fallback) on every protocol.
	 *
	 * @phpstan-var list<string>
	 */
	public const WRONG_ITEM_ALL_PROTOCOLS = [
		"item:OMINOUS_BANNER",
		"block:OMINOUS_BANNER",
		"block:OMINOUS_WALL_BANNER",
	];
}
