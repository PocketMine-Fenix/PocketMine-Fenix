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
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\fenix\network\MultiversionInfo;
use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use function bin2hex;
use function file_put_contents;
use function random_bytes;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;
use function var_export;
use function zlib_encode;
use const DIRECTORY_SEPARATOR;
use const ZLIB_ENCODING_DEFLATE;

final class ModernJavaImportTest extends TestCase{

	/**
	 * @phpstan-return \Generator<string, array{CompoundTag}, void, void>
	 */
	public static function badLevelDatProvider() : \Generator{
		$base = fn() => CompoundTag::create()->setInt("DataVersion", 3953);
		yield "SpawnX as a string" => [$base()->setString("SpawnX", "0")];
		yield "RandomSeed as an int" => [$base()->setInt("RandomSeed", 1)];
		yield "WorldGenSettings as a list" => [$base()->setTag("WorldGenSettings", new ListTag([]))];
		yield "WorldGenSettings.seed as a string" => [$base()->setTag("WorldGenSettings", CompoundTag::create()->setString("seed", "1"))];
		yield "Time as a string" => [$base()->setString("Time", "0")];
		yield "Difficulty as an int" => [$base()->setInt("Difficulty", 2)];
		yield "rainTime as a long" => [$base()->setLong("rainTime", 1)];
		yield "thunderTime as a string" => [$base()->setString("thunderTime", "1")];
		yield "raining as an int" => [$base()->setInt("raining", 1)];
		yield "thundering as a string" => [$base()->setString("thundering", "1")];
	}

	public function testTagsUpstreamCopesWithAreAccepted() : void{
		$data = CompoundTag::create()
			->setInt("DataVersion", 3953)
			->setInt("Time", 1234) //older worlds; BaseNbtWorldData::getTime() reads it
			->setInt("generatorName", 1) //upstream's fix() replaces wrong generator tags
			->setInt("generatorOptions", 1)
			->setByte("Difficulty", 3)
			->setInt("rainTime", 10)
			->setInt("thunderTime", 20)
			->setByte("raining", 1)
			->setByte("thundering", 0);
		$file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix-level-" . bin2hex(random_bytes(4)) . ".dat";
		file_put_contents($file, self::deflate((new BigEndianNbtSerializer())->write(new TreeRoot(CompoundTag::create()->setTag("Data", $data)))));
		try{
			$world = new ModernJavaWorldData($file);
			self::assertSame(1234, $world->getTime());
			self::assertSame(3, $world->getDifficulty());
			self::assertSame("default", $world->getGenerator());
			self::assertSame(10, $world->getRainTime());
		}finally{
			@unlink($file);
		}
	}

	/**
	 * @dataProvider badLevelDatProvider
	 */
	public function testLevelDatWithWrongTagTypesIsACorruptedWorld(CompoundTag $data) : void{
		$file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "fenix-level-" . bin2hex(random_bytes(4)) . ".dat";
		file_put_contents($file, self::deflate((new BigEndianNbtSerializer())->write(new TreeRoot(CompoundTag::create()->setTag("Data", $data)))));
		try{
			$this->expectException(CorruptedWorldException::class);
			new ModernJavaWorldData($file);
		}finally{
			@unlink($file);
		}
	}

	public function testClientGameVersionsAreSanitised() : void{
		self::assertSame("1.26.65", MultiversionInfo::clientGameVersion(["GameVersion" => "1.26.65"]));
		self::assertSame("1.21.130.4", MultiversionInfo::clientGameVersion(["GameVersion" => "1.21.130.4"]));
		self::assertSame("unknown", MultiversionInfo::clientGameVersion(null));
		self::assertSame("unknown", MultiversionInfo::clientGameVersion([]));
		foreach([
			5,
			"\u{00a7}c1.26.65",
			"1.26.65\n",
			"1.26.65 ",
			"1",
			"1.2.3.4.5",
			"12345.1",
			"1.123456",
			"1.26.65-beta",
			str_repeat("9", 500),
			"",
		] as $value){
			self::assertSame("invalid", MultiversionInfo::clientGameVersion(["GameVersion" => $value]), var_export($value, true));
		}
	}

	public function testWorldsAreClassifiedByDataVersion() : void{
		self::assertSame("legacy", JavaWorldFormats::classify(0, false));
		self::assertSame("legacy", JavaWorldFormats::classify(1343, true)); //1.12.2
		self::assertStringContainsString("1.13-1.17", JavaWorldFormats::classify(1451, true));
		self::assertStringContainsString("1.13-1.17", JavaWorldFormats::classify(2730, true)); //1.17.1 must not reach the 1.18 reader
		self::assertStringContainsString(JavaWorldFormats::CONFIG_EXPERIMENTAL_IMPORT, JavaWorldFormats::classify(3953, false));
		self::assertSame("modern", JavaWorldFormats::classify(2860, true));
		self::assertSame("modern", JavaWorldFormats::classify(3953, true));
	}

	private static function deflate(string $data) : string{
		$compressed = zlib_encode($data, ZLIB_ENCODING_DEFLATE);
		if($compressed === false){
			throw new \RuntimeException("zlib_encode failed");
		}
		return $compressed;
	}

	private static function reader() : ModernJavaChunkReader{
		$mappings = JavaBlockMappings::get();
		return new ModernJavaChunkReader(new JavaBlockStateTranslator($mappings), $mappings->getMinDataVersion(), $mappings->getMaxDataVersion());
	}

	/**
	 * @param array{string, array<string, string>}[] $palette
	 * @param array<int, int>                        $blocks
	 */
	private static function chunk(array $palette, array $blocks = []) : CompoundTag{
		return JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(0, $palette, $blocks)]);
	}

	public function testBlocksKeepTheirPosition() : void{
		$palette = [["minecraft:air", []], ["minecraft:stone", []]];
		$blocks = [JavaWorldBuilder::javaIndex(1, 2, 3) => 1, JavaWorldBuilder::javaIndex(15, 15, 0) => 1];
		$chunk = self::reader()->readNbt(self::chunk($palette, $blocks));
		self::assertNotNull($chunk);
		$subChunk = $chunk->getData()->getSubChunks()[0];
		$stone = VanillaBlocks::STONE()->getStateId();
		self::assertSame($stone, $subChunk->getBlockStateId(1, 2, 3));
		self::assertSame($stone, $subChunk->getBlockStateId(15, 15, 0));
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(3, 2, 1), "x and z must not be swapped");
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(2, 1, 3), "x and y must not be swapped");
	}

	public function testUnknownBlocksBecomeRealAir() : void{
		$translator = new JavaBlockStateTranslator(JavaBlockMappings::get());
		self::assertSame([Block::EMPTY_STATE_ID, false], $translator->translate("minecraft:block_that_does_not_exist", [], JavaWorldBuilder::DATA_VERSION_26_1));
		self::assertSame([VanillaBlocks::STONE()->getStateId(), false], $translator->translate("minecraft:stone", [], JavaWorldBuilder::DATA_VERSION_26_1));
		self::assertSame([Block::EMPTY_STATE_ID, false], $translator->translate("stone", [], JavaWorldBuilder::DATA_VERSION_26_1), "names without namespace are not Minecraft blocks");
	}
}
