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
use pocketmine\block\Bed;
use pocketmine\block\Block;
use pocketmine\block\Liquid;
use pocketmine\block\RedstoneWire;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\Slab;
use pocketmine\block\Stair;
use pocketmine\block\utils\SlabType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\block\Wood;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\SubChunk;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function implode;
use function is_dir;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * The Java 1.18+ importer on worlds written by JavaWorldBuilder: exact block states, waterlogging, renames, biomes,
 * what is skipped, and newer worlds being refused.
 */
final class JavaWorldImportTest extends TestCase{
	private string $dir;

	protected function setUp() : void{
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-java-import-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
	}

	protected function tearDown() : void{
		if(is_dir($this->dir)){
			\pocketmine\utils\Filesystem::recursiveUnlink($this->dir);
		}
	}

	/**
	 * Writes a world with the given chunks and opens it with the importer.
	 *
	 * @param CompoundTag[] $chunks
	 */
	private function import(array $chunks) : ModernJavaAnvil{
		$world = Path::join($this->dir, "world");
		JavaWorldBuilder::writeWorld($world, $chunks);
		return new ModernJavaAnvil($world, new \PrefixedLogger(\GlobalLogger::get(), "test"));
	}

	private static function subChunk(?LoadedChunkData $chunk, int $y) : SubChunk{
		self::assertNotNull($chunk);
		return $chunk->getData()->getSubChunks()[$y];
	}

	private static function block(SubChunk $subChunk, int $x, int $y, int $z) : Block{
		return RuntimeBlockStateRegistry::getInstance()->fromStateId($subChunk->getBlockStateId($x, $y, $z));
	}

	private static function inWater(SubChunk $subChunk, int $x, int $y, int $z) : bool{
		$layers = $subChunk->getBlockLayers();
		return isset($layers[1]) && RuntimeBlockStateRegistry::getInstance()->fromStateId($layers[1]->get($x, $y, $z)) instanceof Water;
	}

	public function testBlockStatesKeepTheirProperties() : void{
		$palette = [
			["minecraft:air", []],
			["minecraft:oak_stairs", ["facing" => "east", "half" => "top", "shape" => "straight", "waterlogged" => "false"]],
			["minecraft:stone_slab", ["type" => "top", "waterlogged" => "true"]],
			["minecraft:red_bed", ["facing" => "south", "occupied" => "false", "part" => "head"]],
			["minecraft:red_bed", ["facing" => "south", "occupied" => "false", "part" => "foot"]],
			["minecraft:oak_log", ["axis" => "x"]],
			["minecraft:water", ["level" => "3"]],
			["minecraft:redstone_wire", ["east" => "side", "north" => "none", "power" => "11", "south" => "none", "west" => "side"]],
			["minecraft:stone", []],
		];
		$blocks = [];
		foreach([[1, 0, 1], [2, 0, 1], [3, 0, 1], [3, 0, 2], [4, 0, 1], [5, 0, 1], [6, 0, 1], [15, 15, 15]] as $i => [$x, $y, $z]){
			$blocks[JavaWorldBuilder::javaIndex($x, $y, $z)] = $i + 1;
		}
		$provider = $this->import([JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(4, $palette, $blocks)])]);
		$subChunk = self::subChunk($provider->loadChunk(0, 0), 4);

		$stairs = self::block($subChunk, 1, 0, 1);
		self::assertInstanceOf(Stair::class, $stairs);
		self::assertSame(Facing::EAST, $stairs->getFacing());
		self::assertTrue($stairs->isUpsideDown());
		self::assertFalse(self::inWater($subChunk, 1, 0, 1));

		$slab = self::block($subChunk, 2, 0, 1);
		self::assertInstanceOf(Slab::class, $slab);
		self::assertSame(SlabType::TOP, $slab->getSlabType());
		self::assertTrue(self::inWater($subChunk, 2, 0, 1), "waterlogged blocks get water in the second layer");

		$head = self::block($subChunk, 3, 0, 1);
		$foot = self::block($subChunk, 3, 0, 2);
		self::assertInstanceOf(Bed::class, $head);
		self::assertInstanceOf(Bed::class, $foot);
		self::assertTrue($head->isHeadPart());
		self::assertFalse($foot->isHeadPart());
		self::assertSame(Facing::SOUTH, $head->getFacing());

		$log = self::block($subChunk, 4, 0, 1);
		self::assertInstanceOf(Wood::class, $log);
		self::assertSame(Axis::X, $log->getAxis());

		$water = self::block($subChunk, 5, 0, 1);
		self::assertInstanceOf(Liquid::class, $water);
		self::assertSame(3, $water->getDecay());

		$wire = self::block($subChunk, 6, 0, 1);
		self::assertInstanceOf(RedstoneWire::class, $wire);
		self::assertSame(11, $wire->getOutputSignalStrength());

		self::assertSame(VanillaBlocks::STONE()->getStateId(), $subChunk->getBlockStateId(15, 15, 15));
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(15, 15, 14));
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(1, 1, 0), "x, y and z must not be swapped");
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(0, 1, 1));
	}

	public function testRenamedBlocksFollowTheChunksDataVersion() : void{
		$palette = [["minecraft:air", []], ["minecraft:grass", []], ["minecraft:chain", ["axis" => "y", "waterlogged" => "false"]]];
		$blocks = [JavaWorldBuilder::javaIndex(0, 0, 0) => 1, JavaWorldBuilder::javaIndex(1, 0, 0) => 2];
		$provider = $this->import([
			JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(4, $palette, $blocks)], 3465), //1.20.1
			JavaWorldBuilder::chunk(1, 0, [JavaWorldBuilder::section(4, $palette, $blocks)], JavaWorldBuilder::DATA_VERSION_26_1),
		]);
		$old = self::subChunk($provider->loadChunk(0, 0), 4);
		self::assertSame(VanillaBlocks::TALL_GRASS()->getStateId(), $old->getBlockStateId(0, 0, 0), "1.20.1 grass is today's short_grass");
		self::assertSame(VanillaBlocks::CHAIN()->getName(), self::block($old, 1, 0, 0)->getName(), "1.21.8 and older chain is today's iron_chain");

		$new = self::subChunk($provider->loadChunk(1, 0), 4);
		self::assertSame(Block::EMPTY_STATE_ID, $new->getBlockStateId(0, 0, 0), "there is no grass block in 26.1");
		self::assertStringContainsString("minecraft:grass", implode("\n", $provider->summary()));
	}

	public function testMissingAndUnknownPropertiesUseTheDefaultState() : void{
		//1.18 leaves have no "waterlogged"; an invented property is ignored
		$palette = [["minecraft:air", []], ["minecraft:oak_leaves", ["distance" => "7", "persistent" => "true", "colour" => "blue"]]];
		$provider = $this->import([JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(4, $palette, [0 => 1])], 2860)]);
		self::assertSame(VanillaBlocks::OAK_LEAVES()->getName(), self::block(self::subChunk($provider->loadChunk(0, 0), 4), 0, 0, 0)->getName());
		self::assertStringContainsString("default values were used", implode("\n", $provider->summary()));
	}

	public function testBlocksPocketMineLacksAreReportedAndUnderwaterOnesBecomeWater() : void{
		$palette = [
			["minecraft:water", ["level" => "0"]],
			["minecraft:kelp", ["age" => "4"]],
			["minecraft:piston", ["extended" => "false", "facing" => "up"]],
			["create:shaft", ["axis" => "y"]],
			["minecraft:copper_chest", ["facing" => "north", "type" => "single", "waterlogged" => "true"]],
			["minecraft:oak_stairs", ["facing" => "north", "half" => "bottom", "shape" => "straight", "waterlogged" => "true"]],
		];
		$blocks = [];
		foreach([1, 2, 3, 4, 5] as $x){
			$blocks[JavaWorldBuilder::javaIndex($x - 1, 0, 0)] = $x;
		}
		$provider = $this->import([JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(4, $palette, $blocks)])]);
		$subChunk = self::subChunk($provider->loadChunk(0, 0), 4);

		//PocketMine's world logic reads the first layer only: where the block itself is lost, the water must be there
		self::assertInstanceOf(Water::class, self::block($subChunk, 0, 0, 0), "kelp is not a PocketMine block: its water is in the first layer");
		self::assertFalse(self::inWater($subChunk, 0, 0, 0), "and not again in the second layer");
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(1, 0, 0), "a piston on land becomes air");
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(2, 0, 0), "an unknown block becomes air");
		self::assertInstanceOf(Water::class, self::block($subChunk, 3, 0, 0), "an unsupported waterlogged block becomes water");
		self::assertFalse(self::inWater($subChunk, 3, 0, 0));
		self::assertInstanceOf(Stair::class, self::block($subChunk, 4, 0, 0), "a supported waterlogged block stays itself");
		self::assertTrue(self::inWater($subChunk, 4, 0, 0), "with its water in the second layer");
		$summary = implode("\n", $provider->summary());
		self::assertStringContainsString("Blocks PocketMine does not support yet were left out", $summary);
		self::assertStringContainsString("minecraft:piston", $summary);
		self::assertStringContainsString("Unknown blocks", $summary);
		self::assertStringContainsString("create:shaft", $summary);
	}

	public function testBiomesAreReadPerCell() : void{
		$cells = [];
		for($cell = 0; $cell < 64; ++$cell){
			$cells[$cell] = ($cell & 3) === 0 ? 1 : 0; //cell x 0 desert, the rest plains
		}
		$cells[(3 << 4) | (3 << 2) | 3] = 2; //top corner cell: cherry grove
		$section = JavaWorldBuilder::section(4, [["minecraft:air", []]], [], ["minecraft:plains", "minecraft:desert", "minecraft:cherry_grove", "minecraft:not_a_biome"], $cells);
		$provider = $this->import([JavaWorldBuilder::chunk(0, 0, [$section])]);
		$biomes = self::subChunk($provider->loadChunk(0, 0), 4)->getBiomeArray();

		self::assertSame(BiomeIds::DESERT, $biomes->get(0, 0, 0));
		self::assertSame(BiomeIds::DESERT, $biomes->get(3, 15, 15), "x 0-3 is the first cell column");
		self::assertSame(BiomeIds::PLAINS, $biomes->get(4, 0, 0));
		self::assertSame(BiomeIds::CHERRY_GROVE, $biomes->get(15, 15, 15));
		self::assertSame(BiomeIds::CHERRY_GROVE, $biomes->get(12, 12, 12));
		self::assertSame(BiomeIds::PLAINS, $biomes->get(11, 12, 12));
	}

	public function testChunksTheImporterCannotUseAreSkippedAndCounted() : void{
		$section = JavaWorldBuilder::section(4, [["minecraft:stone", []]]);
		$oldFormat = CompoundTag::create()->setInt("DataVersion", 2730)->setInt("xPos", 1)->setInt("zPos", 0)->setTag("Level", CompoundTag::create()); //1.17
		$provider = $this->import([
			JavaWorldBuilder::chunk(0, 0, [$section]),
			$oldFormat,
			JavaWorldBuilder::chunk(2, 0, [$section], status: "minecraft:features"),
			JavaWorldBuilder::chunk(3, 0, [$section], 6000),
		]);
		$loaded = [];
		foreach($provider->getAllChunks(true) as $coordinates => $chunk){
			$loaded[] = $coordinates;
		}
		self::assertSame([[0, 0]], $loaded);
		self::assertSame(4, $provider->calculateChunkCount());
		$summary = implode("\n", $provider->summary());
		self::assertStringContainsString("1 chunks were last saved before Java 1.18", $summary);
		self::assertStringContainsString("1 chunks Java had not finished generating", $summary);
		self::assertStringContainsString("1 chunks were saved by a Java version newer", $summary);
	}

	public function testNewerWorldsAreRefused() : void{
		$mappings = JavaBlockMappings::get();
		self::assertSame("modern", JavaWorldFormats::classify($mappings->getMaxDataVersion(), true, $mappings->getMaxDataVersion()));
		self::assertStringContainsString("newer Minecraft than this importer knows", JavaWorldFormats::classify($mappings->getMaxDataVersion() + 1, true, $mappings->getMaxDataVersion(), "26.1"));

		$world = Path::join($this->dir, "future");
		JavaWorldBuilder::writeWorld($world, [], 9999);
		$this->expectException(UnsupportedWorldFormatException::class);
		$this->expectExceptionMessage("newer Minecraft");
		JavaWorldFormats::open($world, \GlobalLogger::get(), true);
	}
}
