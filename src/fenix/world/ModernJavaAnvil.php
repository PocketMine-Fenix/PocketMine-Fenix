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

use pocketmine\world\format\io\BaseWorldProvider;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\region\CorruptedRegionException;
use pocketmine\world\format\io\WorldData;
use Symfony\Component\Filesystem\Path;
use function abs;
use function file_exists;
use function morton2d_encode;
use function preg_match;
use function scandir;
use function sort;

/**
 * PocketMine-Fenix (experimental): read-only provider for Java Edition 1.18+ worlds. Like upstream's Anvil provider
 * it is only used to convert the world to the default format when it is loaded; the conversion writes a new world
 * next to it and only moves the original into the backups folder once it has finished, so an interrupted conversion
 * simply starts again.
 *
 * Region files are read through JavaRegionReader, which never writes to them.
 */
final class ModernJavaAnvil extends BaseWorldProvider{
	/** Region coordinates beyond this are outside the playable world (30 million blocks). */
	private const MAX_REGION_COORDINATE = 58594;

	/** @phpstan-var array<int, JavaRegionReader> */
	private array $regions = [];
	private JavaBlockStateTranslator $translator;
	private ModernJavaChunkReader $reader;
	private int $corruptedChunks = 0;
	private bool $closed = false;

	public function __construct(string $path, \Logger $logger, ?JavaBlockMappings $mappings = null){
		parent::__construct($path, $logger);
		$mappings ??= JavaBlockMappings::get();
		$this->translator = new JavaBlockStateTranslator($mappings);
		$this->reader = new ModernJavaChunkReader($this->translator, $mappings->getMinDataVersion(), $mappings->getMaxDataVersion());
	}

	protected function loadLevelData() : WorldData{
		return new ModernJavaWorldData(Path::join($this->getPath(), "level.dat"));
	}

	public function getWorldMinY() : int{
		return -64;
	}

	public function getWorldMaxY() : int{
		return 320;
	}

	/**
	 * @throws CorruptedRegionException
	 */
	private function region(int $regionX, int $regionZ) : ?JavaRegionReader{
		$index = morton2d_encode($regionX, $regionZ);
		if(isset($this->regions[$index])){
			return $this->regions[$index];
		}
		$path = Path::join($this->getPath(), "region", "r.$regionX.$regionZ.mca");
		if(!file_exists($path)){
			return null;
		}
		return $this->regions[$index] = JavaRegionReader::open($path);
	}

	public function loadChunk(int $chunkX, int $chunkZ) : ?LoadedChunkData{
		try{
			$region = $this->region($chunkX >> 5, $chunkZ >> 5);
		}catch(CorruptedRegionException $e){
			throw new CorruptedChunkException($e->getMessage(), 0, $e);
		}
		$nbt = $region?->readChunk($chunkX & 0x1f, $chunkZ & 0x1f, $chunkX, $chunkZ);
		return $nbt !== null ? $this->reader->read($nbt) : null;
	}

	/**
	 * @return array{int, int}[]
	 * @phpstan-return list<array{int, int}>
	 */
	private function regionCoordinates() : array{
		$entries = @scandir(Path::join($this->getPath(), "region"));
		$regions = [];
		foreach($entries === false ? [] : $entries as $entry){
			if(preg_match('/^r\.(-?\d{1,6})\.(-?\d{1,6})\.mca$/D', $entry, $matches) === 1){
				$x = (int) $matches[1];
				$z = (int) $matches[2];
				if(abs($x) <= self::MAX_REGION_COORDINATE && abs($z) <= self::MAX_REGION_COORDINATE){
					$regions[] = [$x, $z];
				}
			}
		}
		sort($regions);
		return $regions;
	}

	public function getAllChunks(bool $skipCorrupted = false, ?\Logger $logger = null) : \Generator{
		foreach($this->regionCoordinates() as [$regionX, $regionZ]){
			try{
				$region = $this->region($regionX, $regionZ);
			}catch(CorruptedRegionException $e){
				if(!$skipCorrupted){
					throw new CorruptedChunkException($e->getMessage(), 0, $e);
				}
				$logger?->error("Skipped region $regionX,$regionZ: " . $e->getMessage());
				continue;
			}
			if($region === null){
				continue;
			}
			for($localZ = 0; $localZ < 32; ++$localZ){
				for($localX = 0; $localX < 32; ++$localX){
					if(!$region->hasChunk($localX, $localZ)){
						continue;
					}
					$chunkX = ($regionX << 5) | $localX;
					$chunkZ = ($regionZ << 5) | $localZ;
					try{
						$chunk = $this->loadChunk($chunkX, $chunkZ);
					}catch(CorruptedChunkException $e){
						if(!$skipCorrupted){
							throw $e;
						}
						++$this->corruptedChunks;
						$logger?->error("Skipped corrupted chunk $chunkX,$chunkZ: " . $e->getMessage());
						continue;
					}
					if($chunk !== null){
						yield [$chunkX, $chunkZ] => $chunk;
					}
				}
			}
			//one region at a time: the next one is opened when needed
			$this->doGarbageCollection();
		}
	}

	public function calculateChunkCount() : int{
		$count = 0;
		foreach($this->regionCoordinates() as [$regionX, $regionZ]){
			try{
				$region = JavaRegionReader::open(Path::join($this->getPath(), "region", "r.$regionX.$regionZ.mca"));
			}catch(CorruptedRegionException){
				continue;
			}
			$count += $region->chunkCount();
			$region->close();
		}
		return $count;
	}

	public function doGarbageCollection() : void{
		foreach($this->regions as $region){
			$region->close();
		}
		$this->regions = [];
	}

	/**
	 * What the import did, for the log.
	 *
	 * @return string[]
	 * @phpstan-return list<string>
	 */
	public function summary() : array{
		$lines = ["Converted " . $this->reader->chunksRead . " chunks of the Overworld (blocks and biomes). Not converted yet: block entities (chests and their items, signs, banners, ...), entities, the Nether and the End."];
		if($this->reader->skippedOldFormat > 0){
			$lines[] = $this->reader->skippedOldFormat . " chunks were last saved before Java 1.18 and were skipped; open the world once in Java (or use \"Optimize World\") to upgrade every chunk, then import again";
		}
		if($this->reader->skippedNotFullyGenerated > 0){
			$lines[] = $this->reader->skippedNotFullyGenerated . " chunks Java had not finished generating were skipped; PocketMine generates them";
		}
		if($this->reader->skippedNewer > 0){
			$lines[] = $this->reader->skippedNewer . " chunks were saved by a Java version newer than this importer and were skipped";
		}
		if($this->reader->skippedWithoutSections > 0){
			$lines[] = $this->reader->skippedWithoutSections . " chunks marked as fully generated had no block data and were skipped";
		}
		if($this->reader->sectionsOutsideWorld > 0){
			$lines[] = $this->reader->sectionsOutsideWorld . " sections with blocks outside the world height (-64 to 319) were dropped";
		}
		if($this->reader->repeatedSections > 0){
			$lines[] = $this->reader->repeatedSections . " repeated sections were dropped (the first one of each height was kept)";
		}
		if($this->corruptedChunks > 0){
			$lines[] = $this->corruptedChunks . " corrupted chunks were skipped";
		}
		return [...$lines, ...$this->translator->summary()];
	}

	public function close() : void{
		$this->doGarbageCollection();
		if(!$this->closed){
			$this->closed = true;
			foreach($this->summary() as $line){
				$this->logger->notice($line);
			}
		}
	}
}
