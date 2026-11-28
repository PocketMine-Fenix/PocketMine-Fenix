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

namespace pocketmine\fenix\world;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntArrayTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\TreeRoot;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use function array_fill;
use function intdiv;
use function zlib_encode;
use const ZLIB_ENCODING_DEFLATE;

final class ModernJavaImportTest extends TestCase{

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
