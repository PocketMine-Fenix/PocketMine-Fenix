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
use pocketmine\nbt\NbtDataException;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use Symfony\Component\Filesystem\Path;
use function array_fill;
use function bin2hex;
use function file_put_contents;
use function implode;
use function intdiv;
use function is_dir;
use function mkdir;
use function mt_rand;
use function mt_srand;
use function pack;
use function random_bytes;
use function str_repeat;
use function strlen;
use function sys_get_temp_dir;

/**
 * The work limits of the Java importer: NBT tags per chunk (parsed and skipped), per region and per import, so that a
 * small hostile download cannot keep the main thread busy for hours.
 */
final class JavaImportBudgetTest extends TestCase{
	private string $dir;
	private string $world;

	protected function setUp() : void{
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-java-budget-" . bin2hex(random_bytes(4)));
		$this->world = Path::join($this->dir, "world");
		mkdir($this->dir);
		JavaWorldBuilder::writeWorld($this->world, []);
	}

	protected function tearDown() : void{
		if(is_dir($this->dir)){
			Filesystem::recursiveUnlink($this->dir);
		}
	}

	/**
	 * A chunk with DataVersion, Status and a root list of $count empty compounds called $name: two bytes per tag on disk.
	 */
	private static function listChunk(string $name, int $count) : string{
		return "\x0a\x00\x00" . "\x03\x00\x0bDataVersion" . pack("N", JavaWorldBuilder::DATA_VERSION_26_1) . "\x08\x00\x06Status\x00\x0eminecraft:full" .
			"\x09" . pack("n", strlen($name)) . $name . "\x0a" . pack("N", $count) . str_repeat("\x00", $count) . "\x00";
	}

	private static function goodChunk(int $x, int $z) : CompoundTag{
		return JavaWorldBuilder::chunk($x, $z, [JavaWorldBuilder::section(4, [["minecraft:stone", []], ["minecraft:dirt", []]], [0 => 1])]);
	}

	/**
	 * A logger that keeps the warnings, and the list it keeps them in.
	 *
	 * @return array{\Logger, \ArrayObject<int, string>}
	 */
	private static function logger() : array{
		/** @var \ArrayObject<int, string> $warnings */
		$warnings = new \ArrayObject();
		$logger = new class($warnings) extends \SimpleLogger{
			/** @param \ArrayObject<int, string> $warnings */
			public function __construct(private \ArrayObject $warnings){}

			public function log($level, $message){
				if($level === \LogLevel::WARNING){
					$this->warnings[] = $message;
				}
			}
		};
		return [$logger, $warnings];
	}

	/**
	 * @return array<int, array{int, int}>
	 */
	private static function loadAll(ModernJavaAnvil $provider, ?\Logger $logger = null) : array{
		$loaded = [];
		foreach($provider->getAllChunks(true, $logger) as $coordinates => $_){
			$loaded[] = $coordinates;
		}
		return $loaded;
	}

	public function testParsedTagsPerChunkAreLimited() : void{
		$walked = 0;
		try{
			JavaNbtReader::read(self::listChunk("sections", JavaNbtReader::DEFAULT_MAX_TAGS), ModernJavaChunkReader::ROOT_TAGS, JavaNbtReader::DEFAULT_MAX_TAGS, $walked);
			self::fail("more than " . JavaNbtReader::DEFAULT_MAX_TAGS . " tags must be refused");
		}catch(NbtDataException $e){
			self::assertStringContainsString("More than " . JavaNbtReader::DEFAULT_MAX_TAGS . " NBT tags", $e->getMessage());
		}
		self::assertGreaterThan(JavaNbtReader::DEFAULT_MAX_TAGS, $walked, "the work done is reported even when the chunk is refused");

		$this->expectException(NbtDataException::class);
		JavaNbtReader::read(self::listChunk("sections", 100_000), ModernJavaChunkReader::ROOT_TAGS); //the old limit (262,144) let this through
	}

	public function testTheDensestRealisticChunkFitsTheLimit() : void{
		//24 sections, each with 128 block states of 4 properties spread evenly: denser than any real build
		mt_srand(1);
		$palette = [];
		for($i = 0; $i < 128; ++$i){
			$palette[] = ["minecraft:oak_stairs", ["facing" => "north", "half" => "bottom", "shape" => "straight", "waterlogged" => "w$i"]];
		}
		$sections = [];
		for($y = -4; $y <= 19; ++$y){
			$blocks = [];
			for($i = 0; $i < 4096; ++$i){
				$blocks[$i] = mt_rand(0, 127);
			}
			$sections[] = JavaWorldBuilder::section($y, $palette, $blocks);
		}
		$walked = 0;
		JavaNbtReader::read(JavaWorldBuilder::encode(JavaWorldBuilder::chunk(0, 0, $sections)), ModernJavaChunkReader::ROOT_TAGS, JavaNbtReader::DEFAULT_MAX_TAGS, $walked);
		self::assertLessThan(intdiv(JavaNbtReader::DEFAULT_MAX_TAGS, 3) * 2, $walked, "at least 1.5 times the densest chunk the tests can build");
	}

	public function testSkippedTagsPerChunkAreLimited() : void{
		//block entities and the like are skipped, but walking through them still costs time
		$walked = 0;
		try{
			JavaNbtReader::read(self::listChunk("block_entities", JavaNbtReader::MAX_SKIPPED_TAGS), ModernJavaChunkReader::ROOT_TAGS, JavaNbtReader::DEFAULT_MAX_TAGS, $walked);
			self::fail("more than " . JavaNbtReader::MAX_SKIPPED_TAGS . " skipped tags must be refused");
		}catch(NbtDataException $e){
			self::assertStringContainsString("in data that is not imported", $e->getMessage());
		}
		self::assertGreaterThan(JavaNbtReader::MAX_SKIPPED_TAGS, $walked);

		$root = JavaNbtReader::read(self::listChunk("block_entities", JavaNbtReader::MAX_SKIPPED_TAGS - 16), ModernJavaChunkReader::ROOT_TAGS, JavaNbtReader::DEFAULT_MAX_TAGS, $walked)->mustGetCompoundTag();
		self::assertNull($root->getTag("block_entities"), "just under the limit, the tags are skipped and the chunk is read");
		self::assertGreaterThan(JavaNbtReader::MAX_SKIPPED_TAGS - 16, $walked, "skipped tags are counted as work");
	}

	public function testEachRegionHasATagBudget() : void{
		$walked = 0;
		JavaNbtReader::read(JavaWorldBuilder::encode(self::goodChunk(0, 0)), ModernJavaChunkReader::ROOT_TAGS, JavaNbtReader::DEFAULT_MAX_TAGS, $walked);
		$chunks = [];
		foreach([0, 32] as $regionX){ //two regions, four chunks each
			for($x = 0; $x < 4; ++$x){
				$chunks[] = self::goodChunk($regionX + $x, 0);
			}
		}
		JavaWorldBuilder::writeWorld($this->world, $chunks);

		[$logger, $warnings] = self::logger();
		$provider = new ModernJavaAnvil($this->world, $logger, null, 2 * $walked - 1);
		self::assertSame([[0, 0], [1, 0], [32, 0], [33, 0]], self::loadAll($provider, $logger), "each region stops once it has used its budget; the next region has its own");
		self::assertCount(2, $warnings, "one line per region");
		self::assertStringContainsString("Region 0,0 needs more than", implode("\n", $warnings->getArrayCopy()));
		self::assertContains("4 corrupted chunks were skipped", $provider->summary());
	}

	public function testTheWholeImportHasABudgetThatGrowsWithTheDataRead() : void{
		//tiny on disk, many tags once read: like the reviewer's hostile chunks, but small enough for a test
		$hostile = JavaWorldBuilder::chunkPayload(self::listChunk("sections", 20000));
		self::assertLessThan(200, strlen($hostile));
		$region0 = array_fill(0, 3, $hostile);
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region($region0));
		JavaWorldBuilder::writeWorld($this->world, [self::goodChunk(32, 0), self::goodChunk(33, 0)]); //region 1,0

		[$logger, $warnings] = self::logger();
		$provider = new ModernJavaAnvil($this->world, $logger, null, ModernJavaAnvil::MAX_REGION_TAGS, 30000);
		self::assertSame([], self::loadAll($provider, $logger), "after two hostile chunks every remaining chunk, also of the next region, is skipped");
		self::assertCount(1, $warnings, "one line for the whole import");
		self::assertStringContainsString("far more work than its size justifies", implode("\n", $warnings->getArrayCopy()));
		self::assertContains("5 corrupted chunks were skipped", $provider->summary());

		//the same good chunks alone, with the same small fixed budget: real chunks pay for themselves
		Filesystem::recursiveUnlink($this->world);
		$good = [];
		for($x = 0; $x < 40; ++$x){
			$good[] = self::goodChunk($x, 0);
		}
		JavaWorldBuilder::writeWorld($this->world, $good);
		[$logger, $warnings] = self::logger();
		self::assertCount(40, self::loadAll(new ModernJavaAnvil($this->world, $logger, null, ModernJavaAnvil::MAX_REGION_TAGS, 30000), $logger));
		self::assertCount(0, $warnings);
	}

	public function testARegionOverItsDecompressedBudgetIsLoggedOnce() : void{
		$chunks = [];
		for($x = 0; $x < 6; ++$x){
			$chunks[] = self::goodChunk($x, 0);
		}
		JavaWorldBuilder::writeWorld($this->world, $chunks);
		$path = Path::join($this->world, "region", "r.0.0.mca");
		$one = strlen((string) JavaRegionReader::open($path)->readChunk(0, 0, 0, 0));
		$region = JavaRegionReader::open($path, 2 * $one + 10);
		$read = 0;
		$refused = 0;
		for($x = 0; $x < 6; ++$x){
			if($region->isOverBudget()){
				break;
			}
			try{
				$region->readChunk($x, 0, $x, 0);
				++$read;
			}catch(CorruptedChunkException){
				++$refused;
			}
		}
		self::assertSame([2, 1], [$read, $refused], "the chunk that crosses the budget is refused, then the region reports it is used up");
		self::assertTrue($region->isOverBudget());
		self::assertGreaterThan(0, $region->getCompressedBytesRead());
	}
}
