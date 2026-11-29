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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntArrayTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use Symfony\Component\Filesystem\Path;
use function array_fill;
use function bin2hex;
use function chr;
use function file_put_contents;
use function gc_collect_cycles;
use function hash_file;
use function implode;
use function is_callable;
use function is_dir;
use function iterator_to_array;
use function memory_get_peak_usage;
use function memory_get_usage;

use function pack;
use function random_bytes;
use function scandir;
use function str_repeat;
use function strlen;
use function substr;
use function substr_replace;
use function sys_get_temp_dir;
use function zlib_encode;
use const ZLIB_ENCODING_DEFLATE;

/**
 * A malformed or hostile Java world must never crash the server or exhaust its memory, and the importer must never
 * write to it. Every case below is a region file built by the test.
 */
final class JavaImportSafetyTest extends TestCase{
	private string $world;

	protected function setUp() : void{
		$this->world = Path::join(sys_get_temp_dir(), "fenix-java-safety-" . bin2hex(random_bytes(4)));
		JavaWorldBuilder::writeWorld($this->world, []);
	}

	protected function tearDown() : void{
		if(is_dir($this->world)){
			Filesystem::recursiveUnlink($this->world);
		}
	}

	private static function goodChunk(int $x, int $z) : string{
		return JavaWorldBuilder::chunkPayload(JavaWorldBuilder::encode(JavaWorldBuilder::chunk($x, $z, [JavaWorldBuilder::section(4, [["minecraft:stone", []]])])));
	}

	private static function rawPayload(string $data, int $compression) : string{
		return pack("N", strlen($data) + 1) . pack("C", $compression) . $data;
	}

	private static function deflate(string $data) : string{
		$compressed = zlib_encode($data, ZLIB_ENCODING_DEFLATE);
		return $compressed === false ? throw new \RuntimeException("zlib_encode failed") : $compressed;
	}

	/**
	 * Region r.0.0 with a good chunk at 0,0 and the given payload at 1,0.
	 */
	private function writeRegion(string $badPayload) : void{
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => $badPayload]));
	}

	private function provider() : ModernJavaAnvil{
		return new ModernJavaAnvil($this->world, new \PrefixedLogger(\GlobalLogger::get(), "safety test"));
	}

	/**
	 * Only the good chunk comes out, and reading the bad one alone fails with CorruptedChunkException.
	 */
	private function assertOnlyTheGoodChunkLoads() : void{
		$provider = $this->provider();
		$loaded = [];
		foreach($provider->getAllChunks(true) as $coordinates => $_){
			$loaded[] = $coordinates;
		}
		self::assertSame([[0, 0]], $loaded);
		self::assertStringContainsString("1 corrupted chunks were skipped", implode("\n", $provider->summary()));

		$this->expectException(CorruptedChunkException::class);
		$provider->loadChunk(1, 0);
	}

	/**
	 * @return \Generator<string, array{\Closure() : string}>
	 */
	public static function badChunkProvider() : \Generator{
		$chunk = fn(CompoundTag $root) => JavaWorldBuilder::chunkPayload(JavaWorldBuilder::encode($root));
		$section = fn(CompoundTag $blockStates) => JavaWorldBuilder::chunk(1, 0, [CompoundTag::create()->setByte("Y", 4)->setTag("block_states", $blockStates)]);
		$palette = fn(int $n) => new ListTag(array_fill(0, $n, CompoundTag::create()->setString("Name", "minecraft:stone")));

		yield "zip bomb (50 MiB of zeros)" => [fn() => self::rawPayload(self::deflate(str_repeat("\0", 50 * 1024 * 1024)), 2)];
		yield "not compressed data" => [fn() => self::rawPayload("definitely not zlib", 2)];
		yield "cut-off compressed data" => [fn() => self::rawPayload(substr(self::deflate(str_repeat("x", 100000)), 0, 50), 2)];
		yield "LZ4 compression" => [fn() => self::rawPayload("lz4 data", 4)];
		yield "unknown compression" => [fn() => self::rawPayload("data", 9)];
		yield "external chunk file missing" => [fn() => self::rawPayload("", 128 | 2)];
		yield "length larger than its sectors" => [fn() => pack("N", 1 << 20) . chr(2) . "x"];
		yield "zero length" => [fn() => pack("N", 0) . chr(2)];
		yield "not NBT" => [fn() => JavaWorldBuilder::chunkPayload("\x0a\x00\x00\x09garbage")];
		yield "too many tags (300000 longs)" => [fn() => $chunk(JavaWorldBuilder::chunk(1, 0, [CompoundTag::create()->setByte("Y", 4)->setTag("block_states", CompoundTag::create()
			->setTag("palette", $palette(2))->setTag("data", JavaWorldBuilder::longArray(array_fill(0, 300000, 0))))]))];
		//600 lists inside each other, each holding one list; the innermost is an empty list of bytes (valid apart from the depth)
		yield "nesting too deep" => [fn() => JavaWorldBuilder::chunkPayload("\x0a\x00\x00\x09\x00\x01a" . str_repeat("\x09\x00\x00\x00\x01", 600) . "\x01\x00\x00\x00\x00\x00")];
		yield "palette of 4097 block states" => [fn() => $chunk($section(CompoundTag::create()->setTag("palette", $palette(4097))))];
		yield "palette index out of range" => [fn() => $chunk($section(CompoundTag::create()->setTag("palette", $palette(2))->setTag("data", JavaWorldBuilder::longArray(array_fill(0, 256, 0x0000000000000005)))))];
		yield "block data too short" => [fn() => $chunk($section(CompoundTag::create()->setTag("palette", $palette(2))->setTag("data", JavaWorldBuilder::longArray([1]))))];
		yield "block data of the wrong type" => [fn() => $chunk($section(CompoundTag::create()->setTag("palette", $palette(2))->setTag("data", new IntArrayTag(array_fill(0, 512, 0)))))];
		yield "palette entries of the wrong type" => [fn() => $chunk($section(CompoundTag::create()->setTag("palette", new ListTag([new StringTag("minecraft:stone")]))))];
		yield "palette entry without a name" => [fn() => $chunk($section(CompoundTag::create()->setTag("palette", new ListTag([CompoundTag::create()]))))];
		yield "sections of the wrong type" => [fn() => $chunk(JavaWorldBuilder::chunk(1, 0, [])->setTag("sections", new ListTag([new StringTag("x")])))];
		yield "65 biomes in a section" => [fn() => $chunk(JavaWorldBuilder::chunk(1, 0, [CompoundTag::create()->setByte("Y", 4)->setTag("biomes", CompoundTag::create()
			->setTag("palette", new ListTag(array_fill(0, 65, new StringTag("minecraft:plains")))))]))];
	}

	/**
	 * @phpstan-param \Closure() : string $payload
	 */
	#[DataProvider("badChunkProvider")]
	public function testABadChunkIsSkippedAndTheRestLoads(\Closure $payload) : void{
		$this->writeRegion($payload());
		gc_collect_cycles();
		$before = memory_get_usage();
		$resetPeak = self::resetPeakFunction();
		$measure = is_callable($resetPeak);
		if($measure){
			$resetPeak();
		}
		try{
			$this->assertOnlyTheGoodChunkLoads();
		}finally{
			if($measure){
				//the cap is 8 MiB of decompressed data; reading must stay far below what a bomb would need
				self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before, "reading a hostile chunk must not use much memory");
			}
		}
	}

	public function testAHeaderEntryOutsideTheFileOnlyBreaksThatChunk() : void{
		$region = JavaWorldBuilder::region([0 => self::goodChunk(0, 0)]);
		$region = substr_replace($region, "\x00\x10\x00\x01", 4, 4); //chunk 1,0 at sector 4096 of a 3-sector file
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), $region);
		$this->assertOnlyTheGoodChunkLoads();
	}

	public function testDamagedAndEmptyRegionFilesAreSkipped() : void{
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0)]));
		file_put_contents(Path::join($this->world, "region", "r.1.0.mca"), "too short for a header");
		file_put_contents(Path::join($this->world, "region", "r.2.0.mca"), "");
		file_put_contents(Path::join($this->world, "region", "r.99999999.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0)]));
		$provider = $this->provider();
		$loaded = [];
		foreach($provider->getAllChunks(true) as $coordinates => $_){
			$loaded[] = $coordinates;
		}
		self::assertSame([[0, 0]], $loaded);
		self::assertSame(1, $provider->calculateChunkCount());

		$this->expectException(CorruptedChunkException::class);
		iterator_to_array($this->provider()->getAllChunks(false), false);
	}

	public function testDataTheImporterDoesNotUseIsNotParsed() : void{
		//300000 block entities: far beyond the tag limit, but skipped without being turned into objects
		$root = JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(4, [["minecraft:stone", []]])])
			->setTag("block_entities", new ListTag(array_fill(0, 300000, CompoundTag::create()->setString("id", "minecraft:chest"))));
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => JavaWorldBuilder::chunkPayload(JavaWorldBuilder::encode($root))]));
		self::assertNotNull($this->provider()->loadChunk(0, 0));
	}

	public function testTheJavaWorldIsNeverWritten() : void{
		$this->writeRegion(self::rawPayload("not zlib", 2));
		file_put_contents(Path::join($this->world, "region", "r.1.0.mca"), "too short for a header");
		$before = self::hashes($this->world);

		$provider = $this->provider();
		foreach($provider->getAllChunks(true) as $_){
			//read everything
		}
		$provider->getWorldData()->save();
		$provider->close();

		self::assertSame($before, self::hashes($this->world), "files and their contents must be unchanged, and nothing may be added");
	}

	/**
	 * memory_reset_peak_usage() exists from PHP 8.2 on; it is called by name so the tests still run (and analyse) on PHP 8.1.
	 */
	private static function resetPeakFunction() : string{
		return "memory_reset_peak_usage";
	}

	/**
	 * @return array<string, string> relative path => SHA-256
	 */
	private static function hashes(string $directory, string $prefix = "") : array{
		$hashes = [];
		$entries = scandir($directory);
		foreach($entries === false ? [] : $entries as $entry){
			if($entry === "." || $entry === ".."){
				continue;
			}
			$path = Path::join($directory, $entry);
			if(is_dir($path)){
				$hashes += self::hashes($path, $prefix . $entry . "/");
			}else{
				$hashes[$prefix . $entry] = (string) hash_file("sha256", $path);
			}
		}
		return $hashes;
	}
}
