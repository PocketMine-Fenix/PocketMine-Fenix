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

use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\region\CorruptedRegionException;
use Symfony\Component\Filesystem\Path;
use function clearstatcache;
use function count;
use function dirname;
use function fclose;
use function filesize;
use function fopen;
use function fread;
use function fseek;
use function inflate_add;
use function inflate_get_status;
use function inflate_init;
use function intdiv;
use function is_file;
use function is_resource;
use function ord;
use function strlen;
use function substr;
use function unpack;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;
use const ZLIB_FINISH;
use const ZLIB_STREAM_END;
use const ZLIB_SYNC_FLUSH;

/**
 * PocketMine-Fenix (experimental): reads one Java Edition region file (.mca) without ever writing to it.
 *
 * Upstream's RegionLoader opens region files for writing and replaces a region it considers corrupted, which must
 * not happen to the world being imported. Every value read from the file is checked before it is used: chunk
 * positions must lie inside the file, lengths inside their sectors, and decompression stops at MAX_CHUNK_SIZE.
 */
final class JavaRegionReader{
	private const SECTOR_SIZE = 4096;
	private const HEADER_SIZE = 2 * self::SECTOR_SIZE;

	private const COMPRESSION_GZIP = 1;
	private const COMPRESSION_ZLIB = 2;
	private const COMPRESSION_NONE = 3;
	private const COMPRESSION_LZ4 = 4;
	private const COMPRESSION_EXTERNAL = 128;

	/** Largest decompressed chunk accepted; normal chunks are well under 1 MiB. */
	public const MAX_CHUNK_SIZE = 8 * 1024 * 1024;
	/** Largest chunk stored outside the region (c.X.Z.mcc), compressed. */
	private const MAX_EXTERNAL_SIZE = 16 * 1024 * 1024;
	/** Compressed input fed to zlib at a time, so that no single step can produce much more than 1 MiB. */
	private const INFLATE_STEP = 1024;

	/**
	 * @param resource                    $handle
	 * @param array<int, array{int, int}> $locations chunk index => [first sector, sector count]
	 */
	private function __construct(
		private string $path,
		private $handle,
		private array $locations
	){}

	/**
	 * @throws CorruptedRegionException
	 */
	public static function open(string $path) : self{
		clearstatcache(true, $path);
		$size = @filesize($path);
		$handle = @fopen($path, "rb");
		if($size === false || $handle === false){
			throw new CorruptedRegionException("Cannot read region file " . $path);
		}
		if($size === 0){
			return new self($path, $handle, []); //Java leaves empty region files behind
		}
		if($size < self::HEADER_SIZE){
			fclose($handle);
			throw new CorruptedRegionException("Region file " . $path . " is shorter than its header");
		}
		$header = fread($handle, self::SECTOR_SIZE);
		if($header === false || strlen($header) !== self::SECTOR_SIZE){
			fclose($handle);
			throw new CorruptedRegionException("Cannot read the header of " . $path);
		}
		$fileSectors = intdiv($size + self::SECTOR_SIZE - 1, self::SECTOR_SIZE);
		$locations = [];
		for($index = 0; $index < 1024; ++$index){
			$entry = substr($header, $index * 4, 4);
			$firstSector = (ord($entry[0]) << 16) | (ord($entry[1]) << 8) | ord($entry[2]);
			$sectorCount = ord($entry[3]);
			if($firstSector === 0 && $sectorCount === 0){
				continue; //no chunk
			}
			//entries that point at the header or past the end are corrupted; reading those chunks fails, the rest work
			$locations[$index] = $firstSector >= 2 && $sectorCount > 0 && $firstSector + $sectorCount <= $fileSectors ? [$firstSector, $sectorCount] : [-1, 0];
		}
		return new self($path, $handle, $locations);
	}

	public function chunkCount() : int{
		return count($this->locations);
	}

	public function hasChunk(int $localX, int $localZ) : bool{
		return isset($this->locations[($localZ << 5) | $localX]);
	}

	/**
	 * Returns the chunk's decompressed NBT, or null if the region has no such chunk.
	 *
	 * @param int $chunkX absolute chunk coordinates, for chunks stored in a separate c.X.Z.mcc file
	 *
	 * @throws CorruptedChunkException
	 */
	public function readChunk(int $localX, int $localZ, int $chunkX, int $chunkZ) : ?string{
		if($localX < 0 || $localX > 31 || $localZ < 0 || $localZ > 31){
			throw new \InvalidArgumentException("Local chunk coordinates must be 0-31");
		}
		$location = $this->locations[($localZ << 5) | $localX] ?? null;
		if($location === null){
			return null;
		}
		[$firstSector, $sectorCount] = $location;
		if($firstSector < 0){
			throw new CorruptedChunkException("Region header entry points outside the region file");
		}
		if(fseek($this->handle, $firstSector * self::SECTOR_SIZE) !== 0){
			throw new CorruptedChunkException("Cannot seek to the chunk");
		}
		$prefix = fread($this->handle, 5);
		if($prefix === false || strlen($prefix) !== 5){
			throw new CorruptedChunkException("Chunk header is cut off");
		}
		/** @var int[] $unpacked */
		$unpacked = unpack("N", $prefix);
		$length = $unpacked[1]; //includes the compression byte
		$compression = ord($prefix[4]);
		if($length < 1 || $length > $sectorCount * self::SECTOR_SIZE - 4){
			throw new CorruptedChunkException("Chunk length $length does not fit its $sectorCount sectors");
		}

		if(($compression & self::COMPRESSION_EXTERNAL) !== 0){
			$compression &= ~self::COMPRESSION_EXTERNAL;
			$data = self::readExternal(Path::join(dirname($this->path), "c.$chunkX.$chunkZ.mcc"));
		}else{
			$data = $length > 1 ? fread($this->handle, $length - 1) : "";
			if($data === false || strlen($data) !== $length - 1){
				throw new CorruptedChunkException("Chunk data is cut off");
			}
		}

		return match($compression){
			self::COMPRESSION_GZIP => self::inflate($data, ZLIB_ENCODING_GZIP),
			self::COMPRESSION_ZLIB => self::inflate($data, ZLIB_ENCODING_DEFLATE),
			self::COMPRESSION_NONE => strlen($data) <= self::MAX_CHUNK_SIZE ? $data : throw new CorruptedChunkException("Chunk is larger than " . self::MAX_CHUNK_SIZE . " bytes"),
			self::COMPRESSION_LZ4 => throw new CorruptedChunkException("LZ4-compressed chunks (region-file-compression=lz4) are not supported; set it back to deflate in Java and let the world save once"),
			default => throw new CorruptedChunkException("Unknown chunk compression type $compression")
		};
	}

	/**
	 * @throws CorruptedChunkException
	 */
	private static function readExternal(string $path) : string{
		clearstatcache(true, $path);
		$size = is_file($path) ? @filesize($path) : false;
		if($size === false){
			throw new CorruptedChunkException("Chunk is stored in " . $path . ", which is missing");
		}
		if($size > self::MAX_EXTERNAL_SIZE){
			throw new CorruptedChunkException("External chunk file " . $path . " is larger than " . self::MAX_EXTERNAL_SIZE . " bytes");
		}
		$handle = @fopen($path, "rb");
		if($handle === false){
			throw new CorruptedChunkException("Cannot read " . $path);
		}
		try{
			$data = $size > 0 ? fread($handle, $size) : "";
		}finally{
			fclose($handle);
		}
		if($data === false || strlen($data) !== $size){
			throw new CorruptedChunkException("Cannot read " . $path);
		}
		return $data;
	}

	/**
	 * Decompresses a little at a time and stops as soon as the output would exceed MAX_CHUNK_SIZE.
	 *
	 * @throws CorruptedChunkException
	 */
	public static function inflate(string $data, int $encoding, int $maxSize = self::MAX_CHUNK_SIZE) : string{
		$context = @inflate_init($encoding);
		if($context === false){
			throw new CorruptedChunkException("Cannot start decompression");
		}
		$out = "";
		$length = strlen($data);
		for($offset = 0; $offset < $length; $offset += self::INFLATE_STEP){
			$last = $offset + self::INFLATE_STEP >= $length;
			$piece = @inflate_add($context, substr($data, $offset, self::INFLATE_STEP), $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
			if($piece === false){
				throw new CorruptedChunkException("Chunk data is not valid compressed data");
			}
			$out .= $piece;
			if(strlen($out) > $maxSize){
				throw new CorruptedChunkException("Chunk is larger than $maxSize bytes once decompressed");
			}
			if(inflate_get_status($context) === ZLIB_STREAM_END){
				break;
			}
		}
		if(inflate_get_status($context) !== ZLIB_STREAM_END){
			throw new CorruptedChunkException("Compressed chunk data is cut off");
		}
		return $out;
	}

	public function close() : void{
		if(is_resource($this->handle)){
			fclose($this->handle);
		}
	}

	public function __destruct(){
		$this->close();
	}
}
