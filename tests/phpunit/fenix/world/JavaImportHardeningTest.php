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
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use Symfony\Component\Filesystem\Path;
use function array_slice;
use function bin2hex;
use function chr;
use function count;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function function_exists;
use function gc_collect_cycles;
use function implode;
use function is_dir;
use function mb_strlen;
use function memory_get_usage;
use function mkdir;
use function pack;
use function posix_mkfifo;
use function random_bytes;
use function rmdir;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function substr_replace;
use function symlink;
use function sys_get_temp_dir;
use function zlib_encode;
use const PHP_OS_FAMILY;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;

/**
 * The review cases for the Java importer: hostile level.dat files, links and special files in the world folder, region
 * headers that reuse sectors, the per-region budget, external chunks, untrusted names, packing widths above 4 bits.
 */
final class JavaImportHardeningTest extends TestCase{
	private string $dir;
	private string $world;

	protected function setUp() : void{
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-java-hardening-" . bin2hex(random_bytes(4)));
		$this->world = Path::join($this->dir, "My World");
		mkdir($this->dir);
		JavaWorldBuilder::writeWorld($this->world, []);
	}

	protected function tearDown() : void{
		if(is_dir($this->dir)){
			Filesystem::recursiveUnlink($this->dir);
		}
	}

	private function provider() : ModernJavaAnvil{
		return new ModernJavaAnvil($this->world, new \PrefixedLogger(\GlobalLogger::get(), "hardening test"));
	}

	private static function goodChunk(int $x, int $z) : string{
		return JavaWorldBuilder::chunkPayload(JavaWorldBuilder::encode(JavaWorldBuilder::chunk($x, $z, [JavaWorldBuilder::section(4, [["minecraft:stone", []]])])));
	}

	private function writeLevelDat(string $bytes) : void{
		file_put_contents(Path::join($this->world, "level.dat"), $bytes);
	}

	private static function gzip(string $data) : string{
		$compressed = zlib_encode($data, ZLIB_ENCODING_GZIP);
		return $compressed === false ? throw new \RuntimeException("gzip failed") : $compressed;
	}

	/**
	 * @return array<int, array{int, int}>
	 */
	private function loadable() : array{
		$loaded = [];
		foreach($this->provider()->getAllChunks(true) as $coordinates => $_){
			$loaded[] = $coordinates;
		}
		return $loaded;
	}

	public function testALevelDatWithoutAUsableNameGetsTheFolderName() : void{
		$data = CompoundTag::create()->setInt("DataVersion", JavaWorldBuilder::DATA_VERSION_26_1);
		$this->writeLevelDat(self::gzip(JavaWorldBuilder::encode(CompoundTag::create()->setTag("Data", $data))));
		self::assertSame("My World", $this->provider()->getWorldData()->getName());

		$this->writeLevelDat(self::gzip(JavaWorldBuilder::encode(CompoundTag::create()->setTag("Data", (clone $data)->setString("LevelName", "\u{a7}cEvil\x1b[2J\nName" . str_repeat("x", 200))))));
		$name = $this->provider()->getWorldData()->getName();
		self::assertStringStartsWith("Evil[2JName", $name, "formatting codes and control characters are removed");
		self::assertSame(ModernJavaWorldData::MAX_NAME_LENGTH, mb_strlen($name));
	}

	/**
	 * @return \Generator<string, array{\Closure() : string}>
	 */
	public static function hostileLevelDatProvider() : \Generator{
		yield "gzip bomb" => [fn() => self::gzip(str_repeat("\0", 64 * 1024 * 1024))];
		yield "larger than 4 MiB" => [fn() => str_repeat("\x1f\x8b", 2 * 1024 * 1024 + 1)];
		yield "not compressed" => [fn() => "plain text"];
		yield "Data of the wrong type" => [fn() => self::gzip(JavaWorldBuilder::encode(CompoundTag::create()->setString("Data", "x")))];
	}

	/**
	 * @phpstan-param \Closure() : string $bytes
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider("hostileLevelDatProvider")]
	public function testAHostileLevelDatIsACorruptedWorld(\Closure $bytes) : void{
		$this->writeLevelDat($bytes());
		$this->expectException(CorruptedWorldException::class);
		ModernJavaWorldData::readDataTag(Path::join($this->world, "level.dat"));
	}

	public function testChunksInTheNewFormatBehindALevelDatWithoutDataVersionAreRefused() : void{
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0)]));
		$this->writeLevelDat(self::gzip(JavaWorldBuilder::encode(CompoundTag::create()->setTag("Data", CompoundTag::create()->setString("DataVersion", "4786")))));
		$this->expectException(UnsupportedWorldFormatException::class);
		$this->expectExceptionMessage("no usable DataVersion");
		JavaWorldFormats::open($this->world, \GlobalLogger::get(), true);
	}

	public function testOneEighteenSnapshotsGetTheirOwnMessage() : void{
		self::assertStringContainsString("1.18 snapshot or pre-release", JavaWorldFormats::classify(2840, true));
		self::assertStringContainsString("1.13-1.17", JavaWorldFormats::classify(2833, true));
	}

	public function testSymbolicLinksAreRefusedBeforeAnythingIsConverted() : void{
		$outside = Path::join($this->dir, "outside");
		mkdir($outside);
		if(!@symlink($outside, Path::join($this->world, "region", "x"))){
			self::markTestSkipped("this system does not allow creating symbolic links");
		}
		self::assertStringContainsString("symbolic link (region", (string) JavaWorldFormats::findUnsafeEntry($this->world));
		$this->expectException(UnsupportedWorldFormatException::class);
		$this->expectExceptionMessage("which the converter will not touch");
		JavaWorldFormats::open($this->world, \GlobalLogger::get(), true);
	}

	public function testWindowsJunctionsToFoldersOutsideTheWorldAreRefused() : void{
		if(PHP_OS_FAMILY !== "Windows"){
			self::markTestSkipped("directory junctions are a Windows feature");
		}
		$outside = Path::join($this->dir, "outside");
		mkdir($outside);
		$junction = Path::join($this->world, "region", "x");
		exec("mklink /J " . escapeshellarg(str_replace("/", "\\", $junction)) . " " . escapeshellarg(str_replace("/", "\\", $outside)) . " 2>NUL", $output, $code);
		if($code !== 0 || !is_dir($junction)){
			self::markTestSkipped("could not create a directory junction");
		}
		try{
			//depending on the PHP build a junction reads as a link outside the world or as neither a file nor a folder
			$unsafe = JavaWorldFormats::findUnsafeEntry($this->world);
			self::assertNotNull($unsafe, "a junction must be refused");
			self::assertStringContainsString("(region", $unsafe);
		}finally{
			@rmdir($junction); //removes the junction, not the folder it points to
		}
	}

	public function testSpecialFilesAreRefused() : void{
		if(!function_exists("posix_mkfifo")){
			self::markTestSkipped("posix_mkfifo() is not available");
		}
		self::assertTrue(posix_mkfifo(Path::join($this->world, "region", "r.0.0.mca"), 0600));
		self::assertStringContainsString("neither a file nor a folder", (string) JavaWorldFormats::findUnsafeEntry($this->world));
		self::assertSame([], $this->loadable(), "a FIFO named like a region file is not opened");
	}

	public function testAPlainWorldFolderIsAccepted() : void{
		mkdir(Path::join($this->world, "data", "deep", "er"), 0777, true);
		file_put_contents(Path::join($this->world, "data", "deep", "er", "raids.dat"), "x");
		self::assertNull(JavaWorldFormats::findUnsafeEntry($this->world));
	}

	public function testChunksSharingSectorsAreRejected() : void{
		$region = JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => self::goodChunk(1, 0), 2 => self::goodChunk(2, 0)]);
		$region = substr_replace($region, substr($region, 0, 4), 4, 4); //chunk 1,0 points at chunk 0,0's sectors
		$region = substr_replace($region, substr($region, 0, 4), 12, 4); //and so does chunk 3,0
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), $region);
		self::assertSame([[2, 0]], $this->loadable(), "every chunk on a shared sector range is rejected, the others load");
	}

	public function testHeaderEntriesPointingAtTheHeaderAreRejected() : void{
		foreach([0, 1] as $sector){
			$region = JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => self::goodChunk(1, 0)]);
			$region = substr_replace($region, "\x00\x00" . chr($sector) . "\x01", 4, 4);
			file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), $region);
			self::assertSame([[0, 0]], $this->loadable(), "sector $sector");
		}
	}

	public function testEachRegionHasADecompressedBudget() : void{
		$path = Path::join($this->world, "region", "r.0.0.mca");
		file_put_contents($path, JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => self::goodChunk(1, 0), 2 => self::goodChunk(2, 0)]));
		$one = strlen((string) JavaRegionReader::open($path)->readChunk(0, 0, 0, 0));
		$region = JavaRegionReader::open($path, 2 * $one + 10);
		self::assertNotNull($region->readChunk(0, 0, 0, 0));
		self::assertNotNull($region->readChunk(1, 0, 1, 0));
		$this->expectException(CorruptedChunkException::class);
		$this->expectExceptionMessage("bytes of chunk data");
		$region->readChunk(2, 0, 2, 0);
	}

	public function testExternalChunkFilesAreReadAndLimited() : void{
		$nbt = JavaWorldBuilder::encode(JavaWorldBuilder::chunk(1, 0, [JavaWorldBuilder::section(4, [["minecraft:stone", []]])]));
		$external = zlib_encode($nbt, ZLIB_ENCODING_DEFLATE);
		file_put_contents(Path::join($this->world, "region", "c.1.0.mcc"), $external === false ? "" : $external);
		$pointer = pack("N", 1) . chr(128 | 2);
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => $pointer]));
		self::assertSame([[0, 0], [1, 0]], $this->loadable(), "a chunk stored in c.1.0.mcc is read from there");

		file_put_contents(Path::join($this->world, "region", "c.1.0.mcc"), str_repeat("\0", 16 * 1024 * 1024 + 1));
		self::assertSame([[0, 0]], $this->loadable(), "an external chunk over 16 MiB is refused");
	}

	public function testAnUncompressedChunkOverTheLimitIsRejected() : void{
		$big = pack("N", JavaRegionReader::MAX_CHUNK_SIZE + 2) . chr(3) . str_repeat("\0", JavaRegionReader::MAX_CHUNK_SIZE + 1);
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => $big]));
		self::assertSame([[0, 0]], $this->loadable());
	}

	public function testABiomeIndexOutOfRangeIsCorruption() : void{
		$section = JavaWorldBuilder::section(4, [["minecraft:stone", []]], [], ["minecraft:plains", "minecraft:desert", "minecraft:forest"]);
		$section->getCompoundTag("biomes")?->setTag("data", JavaWorldBuilder::longArray([0x3, 0])); //2 bits: the first cell says 3
		$chunk = JavaWorldBuilder::chunk(1, 0, [$section]);
		file_put_contents(Path::join($this->world, "region", "r.0.0.mca"), JavaWorldBuilder::region([0 => self::goodChunk(0, 0), 1 => JavaWorldBuilder::chunkPayload(JavaWorldBuilder::encode($chunk))]));
		self::assertSame([[0, 0]], $this->loadable(), "index 3 of a palette of 3 biomes is corrupted");
	}

	public function testSectionsOutsideTheWorldAndRepeatedSectionsAreCounted() : void{
		$stone = [["minecraft:stone", []]];
		$chunk = JavaWorldBuilder::chunk(0, 0, [
			JavaWorldBuilder::section(-5, [["minecraft:air", []]]), //Java's lighting section: not counted
			JavaWorldBuilder::section(-6, $stone),
			JavaWorldBuilder::section(20, $stone),
			JavaWorldBuilder::section(4, $stone),
			JavaWorldBuilder::section(4, [["minecraft:dirt", []]]),
		]);
		JavaWorldBuilder::writeWorld($this->world, [$chunk]);
		$provider = $this->provider();
		$loaded = $provider->loadChunk(0, 0);
		self::assertNotNull($loaded);
		self::assertSame(\pocketmine\block\VanillaBlocks::STONE()->getStateId(), $loaded->getData()->getSubChunks()[4]->getBlockStateId(0, 0, 0), "the first section of a height is kept");
		$summary = implode("\n", $provider->summary());
		self::assertStringContainsString("2 sections with blocks outside the world height", $summary);
		self::assertStringContainsString("1 repeated sections were dropped", $summary);
	}

	public function testAFullChunkWithoutSectionsIsCountedAsDamaged() : void{
		$chunk = JavaWorldBuilder::chunk(0, 0, []);
		$chunk->removeTag("sections");
		JavaWorldBuilder::writeWorld($this->world, [$chunk]);
		$provider = $this->provider();
		self::assertNull($provider->loadChunk(0, 0));
		self::assertStringContainsString("marked as fully generated had no block data", implode("\n", $provider->summary()));
	}

	public function testNestingIsLimited() : void{
		//600 lists inside each other, each with one element; the innermost is an empty list of bytes
		$nbt = "\x0a\x00\x00" . "\x09\x00\x01a" . str_repeat("\x09\x00\x00\x00\x01", 600) . "\x01\x00\x00\x00\x00" . "\x00";
		try{
			JavaNbtReader::read($nbt);
			self::fail("600 levels must be refused");
		}catch(\pocketmine\nbt\NbtDataException $e){
			self::assertStringContainsString("too deep", $e->getMessage());
		}
		$shallow = "\x0a\x00\x00" . "\x09\x00\x01a" . str_repeat("\x09\x00\x00\x00\x01", 100) . "\x01\x00\x00\x00\x00" . "\x00";
		self::assertInstanceOf(CompoundTag::class, JavaNbtReader::read($shallow)->getTag(), "100 levels are fine");
	}

	public function testUntrustedNamesCannotFillTheMemory() : void{
		$translator = new JavaBlockStateTranslator(JavaBlockMappings::get());
		gc_collect_cycles();
		$before = memory_get_usage();
		for($i = 0; $i < 3000; ++$i){
			$name = "evil:" . $i . str_repeat("\x1b[31m\n", 6000); //about 36 KB each, 100 MB in total
			$translator->translate($name, ["p" => str_repeat("v", 30000)], JavaWorldBuilder::DATA_VERSION_26_1);
			$translator->translateBiome($name);
			$translator->translate("minecraft:stone", ["unknown" => $name], JavaWorldBuilder::DATA_VERSION_26_1);
		}
		gc_collect_cycles();
		self::assertLessThan(8 * 1024 * 1024, memory_get_usage() - $before, "only a bounded number of shortened names is kept");

		$summary = implode("\n", $translator->summary());
		self::assertLessThan(20000, strlen($summary));
		self::assertStringContainsString("palette entries of further names", $summary);
		self::assertStringNotContainsString("\x1b", $summary);
		self::assertStringNotContainsString("\n", implode(" ", $translator->summary()), "no line breaks inside a log line");
	}

	public function testPalettesWiderThanFourBitsAreUnpacked() : void{
		$mappings = JavaBlockMappings::get();
		$translator = new JavaBlockStateTranslator($mappings);
		$sides = ["up", "side", "none"];
		$states = [];
		foreach($sides as $east){
			foreach($sides as $north){
				foreach($sides as $south){
					for($power = 0; $power < 16; ++$power){
						$states[] = ["minecraft:redstone_wire", ["east" => $east, "north" => $north, "power" => (string) $power, "south" => $south, "west" => "none"]];
					}
				}
			}
		}
		foreach($mappings->javaBlockNames() as $name){
			$states[] = ["minecraft:$name", []]; //enough entries for 12 bits
		}
		foreach([17, 40, 70, 200, 300, 600, 1500, count($states) > 4096 ? 4096 : count($states)] as $size){
			$palette = array_slice($states, 0, $size);
			$blocks = [];
			for($i = 0; $i < $size; ++$i){
				$blocks[($i * 97) % 4096] = $i;
			}
			$reader = new ModernJavaChunkReader($translator, $mappings->getMinDataVersion(), $mappings->getMaxDataVersion());
			$chunk = $reader->readNbt(JavaWorldBuilder::chunk(0, 0, [JavaWorldBuilder::section(0, $palette, $blocks)]));
			self::assertNotNull($chunk);
			$subChunk = $chunk->getData()->getSubChunks()[0];
			foreach($blocks as $javaIndex => $paletteIndex){
				[$expected, $inWater] = $translator->translate($palette[$paletteIndex][0], $palette[$paletteIndex][1], $mappings->getMaxDataVersion());
				if($inWater && $expected === \pocketmine\block\Block::EMPTY_STATE_ID){
					$expected = $translator->getWaterStateId(); //a lost block under water is water
				}
				self::assertSame($expected, $subChunk->getBlockStateId($javaIndex & 15, ($javaIndex >> 8) & 15, ($javaIndex >> 4) & 15), "palette of $size, entry $paletteIndex");
			}
		}
	}
}
