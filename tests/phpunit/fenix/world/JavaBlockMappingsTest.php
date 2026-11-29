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

	public function testABrokenTableIsRefused() : void{
		$this->expectException(\RuntimeException::class);
		JavaBlockMappings::load(__FILE__);
	}
}
