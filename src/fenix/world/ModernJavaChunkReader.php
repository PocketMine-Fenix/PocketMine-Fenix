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

use pocketmine\block\Block;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\nbt\NBT;
use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;
use function array_fill;
use function array_keys;
use function count;
use function intdiv;
use function pack;
use function zlib_decode;
use const PHP_INT_MAX;

/**
 * PocketMine-Fenix (experimental): reads one Java Edition 1.18+ chunk (paletted "sections" with "block_states").
 * Every malformed input ends in CorruptedChunkException, which the region provider reports and skips, so a damaged
 * world can never crash the server.
 */
final class ModernJavaChunkReader{
	private const SECTION_SIZE = 4096;

	public function __construct(
		private JavaBlockStateTranslator $translator
	){}

	/**
	 * @throws CorruptedChunkException
	 */
	public function read(string $compressed) : LoadedChunkData{
		$decompressed = @zlib_decode($compressed);
		if($decompressed === false){
			throw new CorruptedChunkException("Failed to decompress chunk NBT");
		}
		try{
			return $this->readNbt(JavaNbtReader::read($decompressed)->mustGetCompoundTag());
		}catch(NbtException $e){
			//wrong tag types and missing tags mean the chunk is damaged
			throw new CorruptedChunkException("Invalid Java chunk: " . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * @throws CorruptedChunkException
	 */
	public function readNbt(CompoundTag $root) : LoadedChunkData{
		$sections = $root->getListTag("sections", CompoundTag::class);
		if($sections === null){
			throw new CorruptedChunkException("'sections' list is missing; this is not a Java Edition 1.18+ chunk");
		}

		$biomes = new PalettedBlockArray(BiomeIds::PLAINS);
		$subChunks = [];
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
			$subChunks[$y] = new SubChunk(Block::EMPTY_STATE_ID, [], clone $biomes);
		}

		/** @var CompoundTag $section */
		foreach($sections as $section){
			$sectionY = $section->getByte("Y");
			if($sectionY < Chunk::MIN_SUBCHUNK_INDEX || $sectionY > Chunk::MAX_SUBCHUNK_INDEX){
				continue;
			}
			$blocks = $this->readBlockStates($section->getTag("block_states"), $sectionY);
			if($blocks !== null){
				$subChunks[$sectionY] = new SubChunk(Block::EMPTY_STATE_ID, [$blocks], clone $biomes);
			}
		}

		return new LoadedChunkData(
			data: new ChunkData(
				$subChunks,
				true, //treat as populated so generation does not pile features on top of imported terrain
				[], //entities live in separate entity region files since 1.17 - not imported
				[], //block entities - not imported
			),
			upgraded: true,
			fixerFlags: LoadedChunkData::FIXER_FLAG_ALL
		);
	}

	/**
	 * @throws CorruptedChunkException
	 */
	private function readBlockStates(mixed $blockStates, int $sectionY) : ?PalettedBlockArray{
		if(!$blockStates instanceof CompoundTag){
			return null; //no blocks stored: the section is empty
		}
		$palette = $blockStates->getListTag("palette", CompoundTag::class);
		if($palette === null || $palette->count() === 0){
			return null;
		}

		//one translated id per palette entry, in the same order, so that indices keep pointing at the right entry
		$translated = [];
		/** @var CompoundTag $entry */
		foreach($palette as $entry){
			$name = $entry->getTag("Name");
			$translated[] = $name instanceof StringTag ? $this->translator->translate($name->getValue()) : Block::EMPTY_STATE_ID;
		}

		$data = $blockStates->getTag("data");
		if($data === null || count($translated) === 1){
			$javaIndices = array_fill(0, self::SECTION_SIZE, 0); //single-entry palettes store no data
		}elseif($data instanceof ListTag && ($data->getTagType() === NBT::TAG_Long || $data->count() === 0)){
			$javaIndices = self::unpackIndices(self::longValues($data), count($translated));
		}else{
			throw new CorruptedChunkException("Section y=" . ($sectionY << 4) . " has block data of an unexpected type");
		}

		//Java orders blocks YZX within a section, PocketMine XZY; dedupe ids that map to the same PocketMine state
		$palette = [];
		$indices = array_fill(0, self::SECTION_SIZE, 0);
		foreach($javaIndices as $javaIndex => $paletteIndex){
			if(!isset($translated[$paletteIndex])){
				throw new CorruptedChunkException("Section y=" . ($sectionY << 4) . " references palette entry $paletteIndex of " . count($translated));
			}
			$stateId = $translated[$paletteIndex];
			$palette[$stateId] ??= count($palette);

			$x = $javaIndex & 0x0f;
			$z = ($javaIndex >> 4) & 0x0f;
			$y = ($javaIndex >> 8) & 0x0f;
			$indices[($x << 8) | ($z << 4) | $y] = $palette[$stateId];
		}
		$stateIds = array_keys($palette);
		$bits = self::paletteBitsPerBlock(count($stateIds));
		return PalettedBlockArray::fromData($bits, self::packIndices($indices, $bits), $stateIds);
	}

	/**
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	private static function longValues(ListTag $tag) : array{
		$values = [];
		foreach($tag as $long){
			if($long instanceof LongTag){
				$values[] = $long->getValue();
			}
		}
		return $values;
	}

	/**
	 * Unpacks Java's block state indices: entries of max(4, ceil(log2(palette size))) bits, least significant first,
	 * floor(64 / bits) per long, never spanning two longs (Java 1.16+ layout).
	 *
	 * @param int[] $longs
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	public static function unpackIndices(array $longs, int $paletteSize) : array{
		$bits = 4;
		while((1 << $bits) < $paletteSize){
			++$bits;
		}
		$perLong = intdiv(64, $bits);
		$expectedLongs = intdiv(self::SECTION_SIZE + $perLong - 1, $perLong);
		if(count($longs) < $expectedLongs){
			throw new CorruptedChunkException("Block data has " . count($longs) . " longs, expected $expectedLongs");
		}
		$mask = (1 << $bits) - 1;
		$result = [];
		foreach($longs as $long){
			for($slot = 0; $slot < $perLong && count($result) < self::SECTION_SIZE; ++$slot){
				//logical shift: clear the sign bits that an arithmetic shift copies into the top
				$shift = $slot * $bits;
				$shifted = $shift === 0 ? $long : (($long >> $shift) & (PHP_INT_MAX >> ($shift - 1)));
				$result[] = $shifted & $mask;
			}
		}
		return $result;
	}

	/**
	 * Smallest bits-per-block accepted by PalettedBlockArray that can index the given palette size.
	 */
	public static function paletteBitsPerBlock(int $paletteSize) : int{
		foreach([1, 2, 3, 4, 5, 6, 8, 16] as $bits){
			if((1 << $bits) >= $paletteSize){
				return $bits;
			}
		}
		throw new CorruptedChunkException("Palette too large ($paletteSize entries)");
	}

	/**
	 * Packs indices in PocketMine's layout: little-endian 32-bit words, least significant first, floor(32 / bits)
	 * entries per word, never spanning two words.
	 *
	 * @param int[] $indices
	 */
	public static function packIndices(array $indices, int $bits) : string{
		$perWord = intdiv(32, $bits);
		$out = "";
		$word = 0;
		$inWord = 0;
		foreach($indices as $index){
			$word |= $index << ($inWord * $bits);
			if(++$inWord === $perWord){
				$out .= pack("V", $word & 0xffffffff);
				$word = 0;
				$inWord = 0;
			}
		}
		if($inWord > 0){
			$out .= pack("V", $word & 0xffffffff);
		}
		return $out;
	}
}
