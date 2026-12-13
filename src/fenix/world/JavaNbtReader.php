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

use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\TreeRoot;
use function array_fill_keys;
use function chr;
use function ord;
use function pack;
use function strlen;
use function substr;
use function unpack;

/**
 * PocketMine-Fenix: reads Java Edition (big-endian) NBT that may contain TAG_Long_Array (type 12), which
 * pocketmine/nbt does not support. Every TAG_Long_Array is rewritten into an equivalent TAG_List of TAG_Long
 * before parsing, so modern (1.18+) Java chunks can be read with the stock BigEndianNbtSerializer.
 *
 * The data comes from a world file and is untrusted. The rewrite only ever reads inside the buffer, limits the
 * nesting depth, and limits how many tags reach the parser (each becomes a PHP object). Top-level tags the caller
 * does not need are skipped without being copied, so for example a chunk's block entities cost nothing to read.
 */
final class JavaNbtReader{
	private const TAG_END = 0;
	private const TAG_BYTE = 1;
	private const TAG_SHORT = 2;
	private const TAG_INT = 3;
	private const TAG_LONG = 4;
	private const TAG_FLOAT = 5;
	private const TAG_DOUBLE = 6;
	private const TAG_BYTE_ARRAY = 7;
	private const TAG_STRING = 8;
	private const TAG_LIST = 9;
	private const TAG_COMPOUND = 10;
	private const TAG_INT_ARRAY = 11;
	private const TAG_LONG_ARRAY = 12;

	private const MAX_DEPTH = 512;
	/**
	 * Tags handed to the parser (every element of a long array counts). A chunk of normal terrain has 2-8 thousand;
	 * the densest chunk the tests could build (24 sections, each with 128 block states of 4 properties spread
	 * evenly) has about 33 thousand. Twice that; a chunk at the limit costs about 60 ms and 10 MiB.
	 */
	public const DEFAULT_MAX_TAGS = 65536;
	/**
	 * Tags walked through while skipping a top-level tag (block entities, structures, ...). Skipping costs time but
	 * no memory and is about five times cheaper than parsing, so the limit is higher: a storage room full of shulker
	 * boxes must not cost the blocks of its chunk. Lists of numbers are skipped in one step and count once.
	 */
	public const MAX_SKIPPED_TAGS = 1048576;
	/** Fixed payload size of the numeric tag types, for skipping and copying lists of them in one step. */
	private const FIXED_SIZE = [self::TAG_BYTE => 1, self::TAG_SHORT => 2, self::TAG_INT => 4, self::TAG_LONG => 8, self::TAG_FLOAT => 4, self::TAG_DOUBLE => 8];

	private string $out = "";
	private int $offset = 0;
	private int $tags = 0;
	private int $skippedTags = 0;
	/** While > 0, data is read but not copied (a skipped top-level tag). */
	private int $skipping = 0;

	/**
	 * @param string[]|null $keepRootTags
	 * @phpstan-param array<string, true>|null $keepRootTags
	 */
	private function __construct(
		private string $in,
		private ?array $keepRootTags,
		private int $maxTags
	){}

	/**
	 * @param string[]|null $keepRootTags names of the root compound's tags to keep, or null for all of them
	 * @param int|null      $tagsWalked   set to the number of tags parsed and skipped, also when an exception is thrown
	 * @phpstan-param list<string>|null $keepRootTags
	 * @phpstan-param-out int $tagsWalked
	 *
	 * @throws NbtDataException
	 */
	public static function read(string $buffer, ?array $keepRootTags = null, int $maxTags = self::DEFAULT_MAX_TAGS, ?int &$tagsWalked = null) : TreeRoot{
		return (new BigEndianNbtSerializer())->read(self::rewriteLongArrays($buffer, $keepRootTags, $maxTags, $tagsWalked));
	}

	/**
	 * Returns the same NBT with every TAG_Long_Array replaced by a TAG_List of TAG_Long, and without the root
	 * compound's tags that are not in $keepRootTags.
	 *
	 * @param string[]|null $keepRootTags
	 * @param int|null      $tagsWalked   set to the number of tags parsed and skipped, also when an exception is thrown
	 * @phpstan-param list<string>|null $keepRootTags
	 * @phpstan-param-out int $tagsWalked
	 *
	 * @throws NbtDataException
	 */
	public static function rewriteLongArrays(string $buffer, ?array $keepRootTags = null, int $maxTags = self::DEFAULT_MAX_TAGS, ?int &$tagsWalked = null) : string{
		$rewriter = new self($buffer, $keepRootTags === null ? null : array_fill_keys($keepRootTags, true), $maxTags);
		try{
			$type = $rewriter->byte();
			if($type === self::TAG_END){
				return $buffer;
			}
			$rewriter->out .= chr($type === self::TAG_LONG_ARRAY ? self::TAG_LIST : $type);
			$rewriter->copy($rewriter->unsignedShort()); //root name
			$rewriter->payload($type, 0);
			return $rewriter->out;
		}finally{
			$tagsWalked = $rewriter->tags + $rewriter->skippedTags;
		}
	}

	private function countTag() : void{
		$this->countTags(1);
	}

	private function countTags(int $count) : void{
		if($this->skipping === 0){
			$this->tags += $count;
			if($this->tags > $this->maxTags){
				throw new NbtDataException("More than $this->maxTags NBT tags");
			}
		}else{
			$this->skippedTags += $count;
			if($this->skippedTags > self::MAX_SKIPPED_TAGS){
				throw new NbtDataException("More than " . self::MAX_SKIPPED_TAGS . " NBT tags in data that is not imported");
			}
		}
	}

	private function take(int $length) : string{
		if($length < 0 || $this->offset + $length > strlen($this->in)){
			throw new NbtDataException("Unexpected end of NBT data at offset $this->offset");
		}
		$bytes = substr($this->in, $this->offset, $length);
		$this->offset += $length;
		return $bytes;
	}

	private function copy(int $length) : void{
		$bytes = $this->take($length);
		if($this->skipping === 0){
			$this->out .= $bytes;
		}
	}

	private function emit(string $bytes) : void{
		if($this->skipping === 0){
			$this->out .= $bytes;
		}
	}

	/** @phpstan-return int<0, 255> */
	private function byte() : int{
		return ord($this->take(1));
	}

	/** Reads (and copies) an unsigned short length prefix. */
	private function unsignedShort() : int{
		$bytes = $this->take(2);
		$this->emit($bytes);
		/** @var int[] $unpacked */
		$unpacked = unpack("n", $bytes);
		return $unpacked[1];
	}

	/** Reads (without copying) a signed int length prefix. */
	private function length() : int{
		/** @var int[] $unpacked */
		$unpacked = unpack("N", $this->take(4));
		$value = $unpacked[1];
		if($value >= 0x80000000){
			throw new NbtDataException("Negative NBT array/list length");
		}
		return $value;
	}

	private function writeLength(int $length) : void{
		$this->emit(chr(($length >> 24) & 0xff) . chr(($length >> 16) & 0xff) . chr(($length >> 8) & 0xff) . chr($length & 0xff));
	}

	/** Reads a tag name (an unsigned short length and that many bytes) without copying it. */
	private function name() : string{
		/** @var int[] $unpacked */
		$unpacked = unpack("n", $this->take(2));
		return $this->take($unpacked[1]);
	}

	private function payload(int $type, int $depth) : void{
		if($depth > self::MAX_DEPTH){
			throw new NbtDataException("NBT nesting too deep");
		}
		$this->countTag();
		switch($type){
			case self::TAG_BYTE: $this->copy(1); break;
			case self::TAG_SHORT: $this->copy(2); break;
			case self::TAG_INT: case self::TAG_FLOAT: $this->copy(4); break;
			case self::TAG_LONG: case self::TAG_DOUBLE: $this->copy(8); break;
			case self::TAG_BYTE_ARRAY:
				$length = $this->length();
				$this->writeLength($length);
				$this->copy($length);
				break;
			case self::TAG_STRING:
				$this->copy($this->unsignedShort());
				break;
			case self::TAG_INT_ARRAY:
				$length = $this->length();
				$this->writeLength($length);
				$this->copy($length * 4);
				break;
			case self::TAG_LONG_ARRAY:
				//written as the payload of a TAG_List of TAG_Long, whose elements are tags of their own
				$length = $this->length();
				if($this->skipping === 0 && $this->tags + $length > $this->maxTags){
					throw new NbtDataException("More than $this->maxTags NBT tags");
				}
				$this->emit(chr(self::TAG_LONG));
				$this->writeLength($length);
				$this->copy($length * 8);
				if($this->skipping === 0){
					$this->tags += $length;
				}
				break;
			case self::TAG_LIST:
				$elementType = $this->byte();
				$length = $this->length();
				$this->emit(chr($elementType === self::TAG_LONG_ARRAY ? self::TAG_LIST : $elementType));
				$this->writeLength($length);
				$fixedSize = self::FIXED_SIZE[$elementType] ?? null;
				if($fixedSize !== null){
					//a list of numbers: one bounds check and one copy instead of a call per element
					if($depth + 1 > self::MAX_DEPTH){
						throw new NbtDataException("NBT nesting too deep");
					}
					if($this->skipping === 0){
						$this->countTags($length);
					}
					$this->copy($length * $fixedSize);
					break;
				}
				for($i = 0; $i < $length; ++$i){
					$this->payload($elementType, $depth + 1);
				}
				break;
			case self::TAG_COMPOUND:
				while(($childType = $this->byte()) !== self::TAG_END){
					$name = $this->name();
					$skip = $depth === 0 && $this->keepRootTags !== null && !isset($this->keepRootTags[$name]);
					if($skip){
						++$this->skipping;
					}
					$this->emit(chr($childType === self::TAG_LONG_ARRAY ? self::TAG_LIST : $childType) . pack("n", strlen($name)) . $name);
					$this->payload($childType, $depth + 1);
					if($skip){
						--$this->skipping;
					}
				}
				$this->emit(chr(self::TAG_END));
				break;
			default:
				throw new NbtDataException("Unknown NBT tag type $type");
		}
	}
}
