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

namespace pocketmine\fenix\world;

use PHPUnit\Framework\TestCase;
use pocketmine\data\bedrock\block\BlockStateDeserializeException;
use pocketmine\data\bedrock\LegacyBiomeIdToStringIdMap;
use pocketmine\world\format\io\GlobalBlockStateHandlers;
use function count;
use function implode;
use function sort;

/**
 * The generated table (resources/fenix-java/java-blocks.nbt) against the current Bedrock data: every Bedrock state it
 * can produce must deserialize, every Java state must lead to one, and its biomes must be known. This fails when an
 * upstream sync changes the Bedrock data in a way the table no longer fits; then regenerate it
 * (build/fenix-java-mappings.php, resources/fenix-java/SOURCES.md).
 */
final class JavaBlockMappingsTest extends TestCase{

	public function testTheTableDescribesTheJavaVersionItWasBuiltFor() : void{
		$mappings = JavaBlockMappings::get();
		self::assertSame("26.1", $mappings->getJavaVersion());
		self::assertSame(2860, $mappings->getMinDataVersion(), "1.18");
		self::assertSame(4790, $mappings->getMaxDataVersion(), "26.1.2");
		self::assertGreaterThan(1000, count($mappings->javaBlockNames()));
	}

	public function testEveryBedrockStateOfTheTableDeserializes() : void{
		$upgrader = GlobalBlockStateHandlers::getUpgrader()->getBlockStateUpgrader();
		$deserializer = GlobalBlockStateHandlers::getDeserializer();
		$failures = [];
		$states = JavaBlockMappings::get()->allBedrockStates();
		self::assertGreaterThan(5000, count($states));
		foreach($states as $index => $state){
			try{
				$deserializer->deserialize($upgrader->upgrade($state));
			}catch(BlockStateDeserializeException $e){
				$failures[] = "#$index " . $state->getName() . ": " . $e->getMessage();
			}
		}
		self::assertSame([], $failures, implode("\n", $failures));
	}

	public function testEveryJavaBlockHasADefaultState() : void{
		$mappings = JavaBlockMappings::get();
		$translator = new JavaBlockStateTranslator($mappings);
		foreach($mappings->javaBlockNames() as $name){
			self::assertNotNull($mappings->lookup($name, [], $mappings->getMaxDataVersion()), $name);
			$translator->translate("minecraft:$name", [], $mappings->getMaxDataVersion());
		}
		self::assertStringNotContainsString("Unknown blocks", implode("\n", $translator->summary()));
	}

	public function testEveryBiomeIsKnownToPocketMine() : void{
		$mappings = JavaBlockMappings::get();
		foreach(["plains", "desert", "cherry_grove", "pale_garden", "deep_dark", "mangrove_swamp", "the_void"] as $biome){
			$id = $mappings->biome($biome);
			self::assertNotNull($id, $biome);
			self::assertNotNull(LegacyBiomeIdToStringIdMap::getInstance()->legacyToString($id), "$biome => $id");
		}
		self::assertNull($mappings->biome("not_a_biome"));
	}

	public function testRenamesOnlyApplyToOlderChunks() : void{
		$mappings = JavaBlockMappings::get();
		self::assertNull($mappings->lookup("grass", [], 3698), "1.20.3 renamed grass to short_grass");
		self::assertSame($mappings->lookup("short_grass", [], 3698), $mappings->lookup("grass", [], 3697));
		self::assertSame($mappings->lookup("iron_chain", ["axis" => "x"], 4554), $mappings->lookup("chain", ["axis" => "x"], 4440));
	}

	/**
	 * The generator turns every state that does not deserialize into air, so the check above passes whatever happens.
	 * This pins which Java blocks are air because PocketMine lacks them: a change here (after regenerating the table
	 * or an upstream Bedrock update) has to be looked at.
	 */
	public function testTheBlocksLeftOutAreTheExpectedOnes() : void{
		$expected = [
			"acacia_shelf", "bamboo_shelf", "bee_nest", "beehive", "birch_shelf", "bubble_column", "bush",
			"calibrated_sculk_sensor", "chain_command_block", "cherry_sapling", "cherry_shelf", "closed_eyeblossom",
			"command_block", "composter", "conduit", "copper_chest", "copper_golem_statue", "crafter", "creaking_heart",
			"crimson_shelf", "dark_oak_shelf", "decorated_pot", "dispenser", "dried_ghast", "dripstone_block", "dropper",
			"end_gateway", "end_portal", "exposed_copper_chest", "exposed_copper_golem_statue", "firefly_bush", "frogspawn",
			"golden_dandelion", "grindstone", "honey_block", "jigsaw", "jungle_shelf", "kelp", "kelp_plant", "leaf_litter",
			"lodestone", "mangrove_propagule", "mangrove_shelf", "moss_block", "moss_carpet", "moving_piston",
			"mushroom_stem", "oak_shelf", "observer", "open_eyeblossom", "oxidized_copper_chest",
			"oxidized_copper_golem_statue", "pale_hanging_moss", "pale_moss_block", "pale_moss_carpet", "pale_oak_sapling",
			"pale_oak_shelf", "piston", "piston_head", "pointed_dripstone", "powder_snow", "powder_snow_cauldron",
			"repeating_command_block", "scaffolding", "sculk_catalyst", "sculk_sensor", "sculk_shrieker", "sculk_vein",
			"seagrass", "short_dry_grass", "sniffer_egg", "spruce_shelf", "sticky_piston", "structure_block",
			"suspicious_gravel", "suspicious_sand", "tall_dry_grass", "tall_seagrass", "target", "test_block",
			"test_instance_block", "trial_spawner", "turtle_egg", "vault", "warped_shelf", "waxed_copper_chest",
			"waxed_copper_golem_statue", "waxed_exposed_copper_chest", "waxed_exposed_copper_golem_statue",
			"waxed_oxidized_copper_chest", "waxed_oxidized_copper_golem_statue", "waxed_weathered_copper_chest",
			"waxed_weathered_copper_golem_statue", "weathered_copper_chest", "weathered_copper_golem_statue", "wildflowers"
		];
		$actual = JavaBlockMappings::get()->unsupportedBlockNames();
		sort($actual);
		self::assertSame($expected, $actual);
		self::assertCount(96, $actual);
	}

	public function testABrokenTableIsRefused() : void{
		$this->expectException(\RuntimeException::class);
		JavaBlockMappings::load(__FILE__);
	}
}
