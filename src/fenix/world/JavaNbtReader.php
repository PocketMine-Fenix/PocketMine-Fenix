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

use pocketmine\nbt\BigEndianNbtSerializer;
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\TreeRoot;
use function chr;
use function ord;
use function strlen;
use function substr;
use function unpack;

/**
 * PocketMine-Fenix: reads Java Edition (big-endian) NBT that may contain TAG_Long_Array (type 12), which
 * pocketmine/nbt does not support. Every TAG_Long_Array is rewritten into an equivalent TAG_List of TAG_Long
 * before parsing, so modern (1.18+) Java chunks can be read with the stock BigEndianNbtSerializer.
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

	private string $out = "";
	private int $offset = 0;

	private function __construct(
		private string $in
	){}

	/**
	 * @throws NbtDataException
	 */
	public static function read(string $buffer) : TreeRoot{
		return (new BigEndianNbtSerializer())->read(self::rewriteLongArrays($buffer));
	}

	/**
	 * Returns the same NBT with every TAG_Long_Array replaced by a TAG_List of TAG_Long.
	 *
	 * @throws NbtDataException
	 */
	public static function rewriteLongArrays(string $buffer) : string{
		$rewriter = new self($buffer);
		$type = $rewriter->byte();
		if($type === self::TAG_END){
			return $buffer;
		}
		$rewriter->out .= chr($type === self::TAG_LONG_ARRAY ? self::TAG_LIST : $type);
		$rewriter->copy($rewriter->unsignedShort()); //root name
		$rewriter->payload($type, 0);
		return $rewriter->out . substr($buffer, $rewriter->offset);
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
		$this->out .= $this->take($length);
	}

	/** @phpstan-return int<0, 255> */
	private function byte() : int{
		return ord($this->take(1));
	}

	/** Reads (and copies) an unsigned short length prefix. */
	private function unsignedShort() : int{
		$bytes = $this->take(2);
		$this->out .= $bytes;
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
		$this->out .= chr(($length >> 24) & 0xff) . chr(($length >> 16) & 0xff) . chr(($length >> 8) & 0xff) . chr($length & 0xff);
	}

	private function payload(int $type, int $depth) : void{
		if($depth > self::MAX_DEPTH){
			throw new NbtDataException("NBT nesting too deep");
		}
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
				//written as the payload of a TAG_List of TAG_Long
				$length = $this->length();
				$this->out .= chr(self::TAG_LONG);
				$this->writeLength($length);
				$this->copy($length * 8);
				break;
			case self::TAG_LIST:
				$elementType = $this->byte();
				$length = $this->length();
				$this->out .= chr($elementType === self::TAG_LONG_ARRAY ? self::TAG_LIST : $elementType);
				$this->writeLength($length);
				for($i = 0; $i < $length; ++$i){
					$this->payload($elementType, $depth + 1);
				}
				break;
			case self::TAG_COMPOUND:
				while(($childType = $this->byte()) !== self::TAG_END){
					$this->out .= chr($childType === self::TAG_LONG_ARRAY ? self::TAG_LIST : $childType);
					$this->copy($this->unsignedShort());
					$this->payload($childType, $depth + 1);
				}
				$this->out .= chr(self::TAG_END);
				break;
			default:
				throw new NbtDataException("Unknown NBT tag type $type");
		}
	}
}
