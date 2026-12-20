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

use pocketmine\block\Block;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\nbt\NBT;
use pocketmine\nbt\NbtException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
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
use function str_starts_with;
use function substr;
use const PHP_INT_MAX;

/**
 * PocketMine-Fenix (experimental): reads one Java Edition 1.18+ chunk: the paletted "sections" with their
 * "block_states" (block states with all their properties) and "biomes". Waterlogged blocks get water in the
 * sub-chunk's second block layer, as Bedrock stores them.
 *
 * Every malformed input ends in CorruptedChunkException, which the provider reports and skips, so a damaged world can
 * never crash the server. Chunks this reader cannot use (never re-saved since before 1.18, not fully generated, or
 * newer than the translation table) are skipped and counted instead.
 */
final class ModernJavaChunkReader{
	private const SECTION_SIZE = 4096;
	private const BIOME_CELLS = 64;
	private const MAX_BLOCK_PALETTE = self::SECTION_SIZE;
	private const MAX_BIOME_PALETTE = self::BIOME_CELLS;

	/** Only these top-level chunk tags are parsed; block entities, ticks, heightmaps and so on are skipped. */
	public const ROOT_TAGS = ["DataVersion", "Status", "sections"];

	public int $chunksRead = 0;
	public int $skippedOldFormat = 0;
	public int $skippedNotFullyGenerated = 0;
	public int $skippedNewer = 0;
	/** Chunks Java marked as fully generated that have no "sections". */
	public int $skippedWithoutSections = 0;
	/** Sections with blocks outside the world's height (-64 to 319), which are dropped. */
	public int $sectionsOutsideWorld = 0;
	/** Sections whose Y appeared earlier in the same chunk; the first one is kept. */
	public int $repeatedSections = 0;
	/** NBT tags parsed and skipped by read(), including chunks that turned out to be damaged: the work done so far. */
	public int $tagsWalked = 0;

	public function __construct(
		private JavaBlockStateTranslator $translator,
		private int $minDataVersion,
		private int $maxDataVersion
	){}

	/**
	 * @param string $nbt decompressed chunk NBT
	 *
	 * @return LoadedChunkData|null null if the chunk was skipped (see the counters)
	 * @throws CorruptedChunkException
	 */
	public function read(string $nbt) : ?LoadedChunkData{
		$walked = 0;
		try{
			return $this->readNbt(JavaNbtReader::read($nbt, self::ROOT_TAGS, JavaNbtReader::DEFAULT_MAX_TAGS, $walked)->mustGetCompoundTag());
		}catch(NbtException $e){
			//wrong tag types and missing tags mean the chunk is damaged
			throw new CorruptedChunkException("Invalid Java chunk: " . $e->getMessage(), 0, $e);
		}finally{
			$this->tagsWalked += $walked;
		}
	}

	/**
	 * @throws CorruptedChunkException
	 * @throws NbtException
	 */
	public function readNbt(CompoundTag $root) : ?LoadedChunkData{
		$dataVersionTag = $root->getTag("DataVersion");
		$dataVersion = $dataVersionTag instanceof IntTag ? $dataVersionTag->getValue() : 0;
		$sections = $root->getListTag("sections", CompoundTag::class);
		$status = $root->getTag("Status");
		$statusName = $status instanceof StringTag ? $status->getValue() : "";
		if(str_starts_with($statusName, "minecraft:")){
			$statusName = substr($statusName, 10);
		}
		if($dataVersion < $this->minDataVersion){
			//Java upgrades chunks only when it loads them: chunks nobody visited since before 1.18 are still old
			++$this->skippedOldFormat;
			return null;
		}
		if($dataVersion > $this->maxDataVersion){
			++$this->skippedNewer;
			return null;
		}
		if($sections === null){
			if($statusName === "full"){
				++$this->skippedWithoutSections; //damaged: a finished chunk always has sections
			}else{
				++$this->skippedNotFullyGenerated;
			}
			return null;
		}
		if($statusName !== "full"){
			//terrain at the edge of what Java generated; PocketMine generates these chunks itself
			++$this->skippedNotFullyGenerated;
			return null;
		}

		$plains = new PalettedBlockArray(BiomeIds::PLAINS);
		$subChunks = [];
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
			$subChunks[$y] = new SubChunk(Block::EMPTY_STATE_ID, [], clone $plains);
		}

		$seen = [];
		/** @var CompoundTag $section */
		foreach($sections as $section){
			$sectionY = $section->getByte("Y");
			if($sectionY < Chunk::MIN_SUBCHUNK_INDEX || $sectionY > Chunk::MAX_SUBCHUNK_INDEX){
				//Java keeps one section below and above the world for lighting; one with blocks is counted
				$blockStates = $section->getTag("block_states");
				$palette = $blockStates instanceof CompoundTag ? $blockStates->getListTag("palette", CompoundTag::class) : null;
				$first = $palette !== null && $palette->count() === 1 ? $palette->get(0) : null;
				$onlyAir = $palette === null || $palette->count() === 0 || ($first instanceof CompoundTag && $first->getTag("Name")?->getValue() === "minecraft:air");
				if(!$onlyAir){
					++$this->sectionsOutsideWorld;
				}
				continue;
			}
			if(isset($seen[$sectionY])){
				++$this->repeatedSections;
				continue;
			}
			$seen[$sectionY] = true;
			$layers = $this->readBlockStates($section->getTag("block_states"), $sectionY, $dataVersion);
			$biomes = $this->readBiomes($section->getTag("biomes"), $sectionY) ?? clone $plains;
			$subChunks[$sectionY] = new SubChunk(Block::EMPTY_STATE_ID, $layers, $biomes);
		}

		++$this->chunksRead;
		return new LoadedChunkData(
			data: new ChunkData(
				$subChunks,
				true, //treat as populated so generation does not pile features on top of imported terrain
				[], //entities live in separate entity region files since 1.17 - not imported yet
				[], //block entities - not imported yet
			),
			upgraded: true,
			fixerFlags: LoadedChunkData::FIXER_FLAG_ALL
		);
	}

	/**
	 * @return PalettedBlockArray[] the block layer, plus a water layer if any block stands in water
	 * @phpstan-return list<PalettedBlockArray>
	 *
	 * @throws CorruptedChunkException
	 * @throws NbtException
	 */
	private function readBlockStates(mixed $blockStates, int $sectionY, int $dataVersion) : array{
		if(!$blockStates instanceof CompoundTag){
			return []; //no blocks stored: the section is empty
		}
		$palette = $blockStates->getListTag("palette", CompoundTag::class);
		if($palette === null || $palette->count() === 0){
			return [];
		}
		if($palette->count() > self::MAX_BLOCK_PALETTE){
			throw new CorruptedChunkException("Section y=" . ($sectionY << 4) . " has a palette of " . $palette->count() . " block states");
		}

		//one translated id per palette entry, in the same order, so that indices keep pointing at the right entry
		$translated = [];
		$inWater = [];
		$anyInWater = false;
		/** @var CompoundTag $entry */
		foreach($palette as $entry){
			$properties = [];
			$propertiesTag = $entry->getTag("Properties");
			if($propertiesTag instanceof CompoundTag){
				foreach($propertiesTag as $property => $value){
					if($value instanceof StringTag){
						$properties[$property] = $value->getValue();
					}
				}
			}
			[$stateId, $water] = $this->translator->translate($entry->getString("Name"), $properties, $dataVersion);
			if($water && $stateId === Block::EMPTY_STATE_ID){
				//kelp, seagrass, or a block PocketMine does not support, under water: PocketMine's world logic only reads
				//the first layer, so the water goes there (as water) and not into the second layer under air
				$stateId = $this->translator->getWaterStateId();
				$water = false;
			}
			$translated[] = $stateId;
			$inWater[] = $water;
			$anyInWater = $anyInWater || $water;
		}

		if(count($translated) === 1){
			$layers = [new PalettedBlockArray($translated[0])];
			if($anyInWater){
				$layers[] = new PalettedBlockArray($this->translator->getWaterStateId());
			}
			return $layers;
		}

		$javaIndices = self::readIndices($blockStates->getTag("data"), count($translated), self::SECTION_SIZE, 4, $sectionY);

		//Java palette entries that map to the same PocketMine state share one entry of the new palette
		$palette = [];
		$entryOf = [];
		foreach($translated as $javaEntry => $stateId){
			$entryOf[$javaEntry] = $palette[$stateId] ??= count($palette);
		}

		//Java orders blocks YZX within a section, PocketMine XZY
		$permutation = self::permutation();
		$indices = array_fill(0, self::SECTION_SIZE, 0);
		foreach($javaIndices as $javaIndex => $paletteIndex){
			$indices[$permutation[$javaIndex]] = $entryOf[$paletteIndex];
		}
		$stateIds = array_keys($palette);
		$bits = self::paletteBitsPerBlock(count($stateIds));
		$layers = [PalettedBlockArray::fromData($bits, self::packIndices($indices, $bits), $stateIds)];
		if($anyInWater){
			$waterIndices = array_fill(0, self::SECTION_SIZE, 0);
			foreach($javaIndices as $javaIndex => $paletteIndex){
				if($inWater[$paletteIndex]){
					$waterIndices[$permutation[$javaIndex]] = 1;
				}
			}
			$layers[] = PalettedBlockArray::fromData(1, self::packIndices($waterIndices, 1), [Block::EMPTY_STATE_ID, $this->translator->getWaterStateId()]);
		}
		return $layers;
	}

	/**
	 * Java index (YZX) => PocketMine index (XZY) of every block of a section.
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 */
	private static function permutation() : array{
		static $permutation = null;
		if($permutation === null){
			$permutation = [];
			for($javaIndex = 0; $javaIndex < self::SECTION_SIZE; ++$javaIndex){
				$permutation[] = (($javaIndex & 0x0f) << 8) | ((($javaIndex >> 4) & 0x0f) << 4) | (($javaIndex >> 8) & 0x0f);
			}
		}
		return $permutation;
	}

	/**
	 * Java stores one biome per 4x4x4 cell; PocketMine one per block.
	 *
	 * @throws CorruptedChunkException
	 * @throws NbtException
	 */
	private function readBiomes(mixed $biomes, int $sectionY) : ?PalettedBlockArray{
		if(!$biomes instanceof CompoundTag){
			return null;
		}
		$palette = $biomes->getListTag("palette", StringTag::class);
		if($palette === null || $palette->count() === 0){
			return null;
		}
		if($palette->count() > self::MAX_BIOME_PALETTE){
			throw new CorruptedChunkException("Section y=" . ($sectionY << 4) . " has a palette of " . $palette->count() . " biomes");
		}
		$ids = [];
		/** @var StringTag $name */
		foreach($palette as $name){
			$ids[] = $this->translator->translateBiome($name->getValue());
		}
		if(count($ids) === 1){
			return new PalettedBlockArray($ids[0]);
		}
		$cells = self::readIndices($biomes->getTag("data"), count($ids), self::BIOME_CELLS, 1, $sectionY);

		$palette = [];
		$cellIndices = [];
		foreach($cells as $cell => $paletteIndex){
			$id = $ids[$paletteIndex];
			$cellIndices[$cell] = $palette[$id] ??= count($palette);
		}
		//PocketMine's index is XZY, so each x,z column of 16 blocks is 4 cells of 4 (Java's cell order is YZX)
		$indices = [];
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$cellXZ = (($z >> 2) << 2) | ($x >> 2);
				for($cellY = 0; $cellY < 4; ++$cellY){
					$value = $cellIndices[($cellY << 4) | $cellXZ];
					$indices[] = $value;
					$indices[] = $value;
					$indices[] = $value;
					$indices[] = $value;
				}
			}
		}
		$biomeIds = array_keys($palette);
		$bits = self::paletteBitsPerBlock(count($biomeIds));
		return PalettedBlockArray::fromData($bits, self::packIndices($indices, $bits), $biomeIds);
	}

	/**
	 * Palette indices of a section: all 0 for a single-entry palette, otherwise unpacked from the "data" longs. Every
	 * index is checked against the palette.
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 *
	 * @throws CorruptedChunkException
	 */
	private static function readIndices(mixed $data, int $paletteSize, int $count, int $minBits, int $sectionY) : array{
		if($paletteSize === 1){
			return array_fill(0, $count, 0); //single-entry palettes store no data
		}
		if(!$data instanceof ListTag || ($data->count() > 0 && $data->getTagType() !== NBT::TAG_Long)){
			throw new CorruptedChunkException("Section y=" . ($sectionY << 4) . " has palette data of an unexpected type");
		}
		$indices = self::unpackIndices(self::longValues($data), $paletteSize, $count, $minBits);
		foreach($indices as $index){
			if($index >= $paletteSize){
				throw new CorruptedChunkException("Section y=" . ($sectionY << 4) . " references palette entry $index of $paletteSize");
			}
		}
		return $indices;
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
	 * Unpacks Java's palette indices: entries of max($minBits, ceil(log2(palette size))) bits, least significant first,
	 * floor(64 / bits) per long, never spanning two longs (Java 1.16+ layout). Block states use at least 4 bits,
	 * biomes at least 1.
	 *
	 * @param int[] $longs
	 *
	 * @return int[]
	 * @phpstan-return list<int>
	 * @throws CorruptedChunkException
	 */
	public static function unpackIndices(array $longs, int $paletteSize, int $count = self::SECTION_SIZE, int $minBits = 4) : array{
		$bits = $minBits;
		while((1 << $bits) < $paletteSize){
			++$bits;
		}
		$perLong = intdiv(64, $bits);
		$expectedLongs = intdiv($count + $perLong - 1, $perLong);
		if(count($longs) < $expectedLongs){
			throw new CorruptedChunkException("Palette data has " . count($longs) . " longs, expected $expectedLongs");
		}
		$mask = (1 << $bits) - 1;
		$result = [];
		$remaining = $count;
		for($i = 0; $i < $expectedLongs; ++$i){
			$long = $longs[$i];
			$slots = $remaining < $perLong ? $remaining : $perLong;
			$remaining -= $slots;
			//the lowest slot first, then a logical shift (clearing the sign bits an arithmetic shift copies in)
			$result[] = $long & $mask;
			for($slot = 1; $slot < $slots; ++$slot){
				$shift = $slot * $bits;
				$result[] = ($long >> $shift) & (PHP_INT_MAX >> ($shift - 1)) & $mask;
			}
		}
		return $result;
	}

	/**
	 * Smallest bits-per-block accepted by PalettedBlockArray that can index the given palette size.
	 *
	 * @throws CorruptedChunkException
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
