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
use pocketmine\nbt\NBT;
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\LongTag;
use function chr;
use function count;
use function pack;
use function strlen;
use const PHP_INT_MAX;

final class JavaNbtReaderTest extends TestCase{

	private static function nbtString(string $name) : string{
		return pack("n", strlen($name)) . $name;
	}

	private static function longArray(int ...$values) : string{
		$out = pack("N", count($values));
		foreach($values as $v){
			$out .= pack("J", $v);
		}
		return $out;
	}

	public function testLongArrayBecomesListOfLongs() : void{
		//root compound { "data": long[] {1, -1, PHP_INT_MAX}, "Status": "full", "sections": list<long[]> [ {7} ] }
		$nbt = chr(NBT::TAG_Compound) . self::nbtString("") .
			chr(12) . self::nbtString("data") . self::longArray(1, -1, PHP_INT_MAX) .
			chr(NBT::TAG_String) . self::nbtString("Status") . self::nbtString("full") .
			chr(NBT::TAG_List) . self::nbtString("sections") . chr(12) . pack("N", 1) . self::longArray(7) .
			chr(NBT::TAG_End);

		$root = JavaNbtReader::read($nbt)->mustGetCompoundTag();

		$data = $root->getListTag("data", LongTag::class);
		self::assertNotNull($data);
		self::assertSame([1, -1, PHP_INT_MAX], $data->getAllValues());
		self::assertSame("full", $root->getString("Status"));

		$sections = $root->getListTag("sections", ListTag::class);
		self::assertNotNull($sections);
		$first = $sections->first();
		self::assertInstanceOf(ListTag::class, $first);
		self::assertSame([7], $first->getAllValues());
	}

	public function testNbtWithoutLongArraysIsUnchanged() : void{
		$nbt = chr(NBT::TAG_Compound) . self::nbtString("") .
			chr(NBT::TAG_Int) . self::nbtString("DataVersion") . pack("N", 3953) .
			chr(NBT::TAG_End);
		self::assertSame($nbt, JavaNbtReader::rewriteLongArrays($nbt));
		self::assertInstanceOf(CompoundTag::class, JavaNbtReader::read($nbt)->getTag());
	}

	public function testTruncatedDataThrows() : void{
		$nbt = chr(NBT::TAG_Compound) . self::nbtString("") . chr(12) . self::nbtString("data") . pack("N", 4) . pack("J", 1);
		$this->expectException(NbtDataException::class);
		JavaNbtReader::read($nbt);
	}
}
