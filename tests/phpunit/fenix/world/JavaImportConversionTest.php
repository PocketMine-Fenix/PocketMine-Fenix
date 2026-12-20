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
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\FormatConverter;
use pocketmine\world\format\io\leveldb\LevelDB;
use pocketmine\world\format\io\WorldProviderManager;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function extension_loaded;
use function file_put_contents;
use function hash_file;
use function is_dir;
use function mkdir;
use function random_bytes;
use function scandir;
use function sys_get_temp_dir;

/**
 * A Java world converted the way WorldManager converts it on load (FormatConverter to the default LevelDB format):
 * the result has the blocks and biomes, the original is moved to the backups folder unchanged, and an interrupted
 * conversion does not stop the next one.
 */
final class JavaImportConversionTest extends TestCase{
	private string $dir;

	protected function setUp() : void{
		if(!extension_loaded("leveldb")){
			self::markTestSkipped("ext-leveldb is not loaded");
		}
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-java-convert-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
	}

	protected function tearDown() : void{
		if(isset($this->dir) && is_dir($this->dir)){
			Filesystem::recursiveUnlink($this->dir);
		}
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

	public function testAConvertedWorldHasTheBlocksAndBiomesAndTheOriginalIsKeptUnchanged() : void{
		$world = Path::join($this->dir, "world");
		$palette = [["minecraft:air", []], ["minecraft:oak_stairs", ["facing" => "west", "half" => "bottom", "shape" => "straight", "waterlogged" => "true"]], ["minecraft:stone", []]];
		$chunks = [];
		foreach([[0, 0], [1, 0], [-1, -1], [40, 3]] as [$x, $z]){ //two regions
			$chunks[] = JavaWorldBuilder::chunk($x, $z, [
				JavaWorldBuilder::section(-4, [["minecraft:stone", []]]),
				JavaWorldBuilder::section(4, $palette, [JavaWorldBuilder::javaIndex(5, 6, 7) => 1, JavaWorldBuilder::javaIndex(0, 0, 0) => 2], ["minecraft:desert"]),
			]);
		}
		JavaWorldBuilder::writeWorld($world, $chunks);
		$original = self::hashes($world);

		//a conversion that was interrupted earlier left this behind; FormatConverter starts again from scratch
		mkdir($world . "_converted");
		file_put_contents(Path::join($world . "_converted", "half-written"), "x");

		$manager = new WorldProviderManager();
		$provider = JavaWorldFormats::open($world, \GlobalLogger::get(), true);
		$converter = new FormatConverter($provider, $manager->getDefault(), Path::join($this->dir, "backups"), \GlobalLogger::get());
		$converter->execute();

		self::assertTrue(LevelDB::isValid($world), "the world folder now holds the converted world");
		self::assertSame($original, self::hashes($converter->getBackupPath()), "the original files are in the backup, unchanged");
		self::assertDirectoryDoesNotExist($world . "_converted");

		$converted = $manager->getDefault()->fromPath($world, \GlobalLogger::get());
		try{
			foreach([[0, 0], [1, 0], [-1, -1], [40, 3]] as [$x, $z]){
				$chunk = $converted->loadChunk($x, $z);
				self::assertNotNull($chunk, "chunk $x,$z");
				$subChunks = $chunk->getData()->getSubChunks();
				self::assertSame(VanillaBlocks::STONE()->getStateId(), $subChunks[-4]->getBlockStateId(3, 3, 3));
				self::assertSame(VanillaBlocks::STONE()->getStateId(), $subChunks[4]->getBlockStateId(0, 0, 0));
				self::assertSame(VanillaBlocks::OAK_STAIRS()->getName(), \pocketmine\block\RuntimeBlockStateRegistry::getInstance()->fromStateId($subChunks[4]->getBlockStateId(5, 6, 7))->getName());
				self::assertCount(2, $subChunks[4]->getBlockLayers(), "the waterlogged stairs keep their water layer");
				self::assertSame(BiomeIds::DESERT, $subChunks[4]->getBiomeArray()->get(5, 6, 7));
			}
			self::assertNull($converted->loadChunk(2, 0));
		}finally{
			$converted->close();
		}
	}
}
