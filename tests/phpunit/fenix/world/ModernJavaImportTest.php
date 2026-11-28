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
use pocketmine\nbt\tag\IntArrayTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use function array_fill;
use function bin2hex;
use function file_put_contents;
use function intdiv;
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

	private static function javaIndex(int $x, int $y, int $z) : int{
		return ($y << 8) | ($z << 4) | $x;
	}

	/**
	 * Packs 4096 indices the way Java 1.16+ does with 4 bits per entry.
	 *
	 * @param int[] $indices
	 */
	private static function packJava4Bit(array $indices) : ListTag{
		$longs = [];
		for($i = 0; $i < 4096; $i += 16){
			$long = 0;
			for($j = 0; $j < 16; ++$j){
				$long |= $indices[$i + $j] << ($j * 4);
			}
			$longs[] = new LongTag($long);
		}
		return new ListTag($longs);
	}

	/**
	 * @param CompoundTag[] $palette
	 */
	private static function chunk(array $palette, ListTag|IntArrayTag|null $data) : CompoundTag{
		$blockStates = CompoundTag::create()->setTag("palette", new ListTag($palette));
		if($data !== null){
			$blockStates->setTag("data", $data);
		}
		return CompoundTag::create()
			->setInt("DataVersion", 3953)
			->setTag("sections", new ListTag([
				CompoundTag::create()->setByte("Y", 0)->setTag("block_states", $blockStates),
			]));
	}

	private static function reader() : ModernJavaChunkReader{
		return new ModernJavaChunkReader(new JavaBlockStateTranslator());
	}

	public function testBlocksKeepTheirPositionAndNamelessEntriesBecomeAir() : void{
		$indices = array_fill(0, 4096, 0);
		$indices[self::javaIndex(1, 2, 3)] = 1; //stone
		$indices[self::javaIndex(2, 2, 3)] = 2; //palette entry without a Name
		$indices[self::javaIndex(15, 15, 0)] = 1;
		$palette = [
			CompoundTag::create()->setString("Name", "minecraft:air"),
			CompoundTag::create()->setString("Name", "minecraft:stone"),
			CompoundTag::create()->setTag("Properties", CompoundTag::create()),
		];

		$subChunk = self::reader()->readNbt(self::chunk($palette, self::packJava4Bit($indices)))->getData()->getSubChunks()[0];
		$stone = VanillaBlocks::STONE()->getStateId();
		self::assertSame($stone, $subChunk->getBlockStateId(1, 2, 3));
		self::assertSame($stone, $subChunk->getBlockStateId(15, 15, 0));
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(2, 2, 3));
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(3, 2, 1), "x and z must not be swapped");
		self::assertSame(Block::EMPTY_STATE_ID, $subChunk->getBlockStateId(2, 1, 3), "x and y must not be swapped");
	}

	public function testUnknownBlocksBecomeRealAir() : void{
		$translator = new JavaBlockStateTranslator();
		self::assertSame(Block::EMPTY_STATE_ID, $translator->translate("minecraft:block_that_does_not_exist"));
		self::assertSame(VanillaBlocks::STONE()->getStateId(), $translator->translate("stone"));
	}

	public function testPaletteIndexOutOfRangeIsReportedAsCorruption() : void{
		$indices = array_fill(0, 4096, 0);
		$indices[100] = 5;
		$palette = [
			CompoundTag::create()->setString("Name", "minecraft:air"),
			CompoundTag::create()->setString("Name", "minecraft:stone"),
		];
		$this->expectException(CorruptedChunkException::class);
		self::reader()->readNbt(self::chunk($palette, self::packJava4Bit($indices)));
	}

	public function testShortBlockDataIsReportedAsCorruption() : void{
		$palette = [
			CompoundTag::create()->setString("Name", "minecraft:air"),
			CompoundTag::create()->setString("Name", "minecraft:stone"),
		];
		$this->expectException(CorruptedChunkException::class);
		self::reader()->readNbt(self::chunk($palette, new ListTag([new LongTag(1)])));
	}

	public function testWrongDataTypeIsReportedAsCorruption() : void{
		$palette = [
			CompoundTag::create()->setString("Name", "minecraft:air"),
			CompoundTag::create()->setString("Name", "minecraft:stone"),
		];
		$this->expectException(CorruptedChunkException::class);
		self::reader()->readNbt(self::chunk($palette, new IntArrayTag(array_fill(0, intdiv(4096, 8), 0))));
	}

	private static function deflate(string $data) : string{
		$compressed = zlib_encode($data, ZLIB_ENCODING_DEFLATE);
		if($compressed === false){
			throw new \RuntimeException("zlib_encode failed");
		}
		return $compressed;
	}

	/**
	 * @return string[][]
	 * @phpstan-return array<string, array{string}>
	 */
	public static function damagedChunkProvider() : array{
		$nbt = new BigEndianNbtSerializer();
		return [
			"not zlib" => ["definitely not a chunk"],
			"not NBT" => [self::deflate("\x0a\x00\x00\x09garbage")],
			"sections of the wrong type" => [self::deflate($nbt->write(new TreeRoot(CompoundTag::create()->setTag("sections", new ListTag([new StringTag("x")])))))],
			"no sections" => [self::deflate($nbt->write(new TreeRoot(CompoundTag::create()->setInt("DataVersion", 3953))))],
			"palette entries of the wrong type" => [self::deflate($nbt->write(new TreeRoot(CompoundTag::create()->setTag("sections", new ListTag([
				CompoundTag::create()->setByte("Y", 0)->setTag("block_states", CompoundTag::create()->setTag("palette", new ListTag([new StringTag("minecraft:stone")]))),
			])))))],
		];
	}

	/**
	 * @dataProvider damagedChunkProvider
	 */
	public function testDamagedChunksOnlyThrowCorruptedChunkException(string $data) : void{
		$this->expectException(CorruptedChunkException::class);
		self::reader()->read($data);
	}
}
