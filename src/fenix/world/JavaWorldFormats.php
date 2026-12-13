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

use pocketmine\nbt\tag\IntTag;
use pocketmine\world\format\io\exception\CorruptedChunkException;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use pocketmine\world\format\io\ReadOnlyWorldProviderManagerEntry;
use pocketmine\world\format\io\region\Anvil;
use pocketmine\world\format\io\region\CorruptedRegionException;
use pocketmine\world\format\io\region\McRegion;
use pocketmine\world\format\io\region\PMAnvil;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\format\io\WorldProviderManager;
use Symfony\Component\Filesystem\Path;
use function array_pop;
use function basename;
use function count;
use function dirname;
use function file_exists;
use function is_dir;
use function is_file;
use function is_link;
use function preg_match;
use function realpath;
use function rtrim;
use function scandir;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function substr;
use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;

/**
 * PocketMine-Fenix: decides which provider opens a Java Edition (Anvil) world, by its level.dat data version.
 *
 * Every world in a format that has to be converted (also upstream's McRegion and PMAnvil, and Anvil worlds with the
 * experimental import switched off) is first checked by checkBeforeConversion(), because upstream's converter follows
 * links when it deletes and copies folders.
 *
 * - before 1.13 (data version < 1451): upstream's Anvil provider, unchanged;
 * - 1.18 up to the Java version of the translation table (JavaBlockMappings): the experimental ModernJavaAnvil, only
 *   if level-settings.experimental-java-import is enabled in pocketmine.yml;
 * - newer Java versions: refused, rather than translated with data that does not know their blocks;
 * - anything else: refused with an explanation instead of failing chunk by chunk.
 */
final class JavaWorldFormats{
	public const CONFIG_EXPERIMENTAL_IMPORT = "level-settings.experimental-java-import";

	/** Java 1.13 "the flattening": block ids became names, which upstream's Anvil reader does not understand. */
	public const DATA_VERSION_1_13 = 1451;
	/** Java 1.18: "sections" with "block_states"/"biomes" palettes and a -64..319 world height. */
	public const DATA_VERSION_1_18 = 2860;
	/** 21w37a, the first 1.18 snapshot with the 1.18 chunk format; snapshot formats changed until the release. */
	public const DATA_VERSION_1_18_FIRST_SNAPSHOT = 2834;

	private const MAX_FOLDER_DEPTH = 32;
	private const MAX_FOLDER_ENTRIES = 2_000_000;
	/** Region files looked at to tell an old world from a 1.18+ world whose level.dat lost its DataVersion. */
	private const PROBED_REGIONS = 4;

	private function __construct(){
		//NOOP
	}

	public static function register(WorldProviderManager $manager, bool $experimentalModernImport) : void{
		$manager->addProvider(new ReadOnlyWorldProviderManagerEntry(
			Anvil::isValid(...),
			static fn(string $path, \Logger $logger) : WorldProvider => self::open($path, $logger, $experimentalModernImport)
		), "anvil", overwrite: true);
		//the other read-only formats are converted when they load too, by the same converter: the same checks first
		$manager->addProvider(new ReadOnlyWorldProviderManagerEntry(
			McRegion::isValid(...),
			static function(string $path, \Logger $logger) : WorldProvider{
				self::checkBeforeConversion($path);
				return new McRegion($path, $logger);
			}
		), "mcregion", overwrite: true);
		$manager->addProvider(new ReadOnlyWorldProviderManagerEntry(
			PMAnvil::isValid(...),
			static function(string $path, \Logger $logger) : WorldProvider{
				self::checkBeforeConversion($path);
				return new PMAnvil($path, $logger);
			}
		), "pmanvil", overwrite: true);
	}

	/**
	 * @throws CorruptedWorldException
	 * @throws UnsupportedWorldFormatException
	 */
	public static function open(string $path, \Logger $logger, bool $experimentalModernImport) : WorldProvider{
		self::checkBeforeConversion($path);

		$dataVersion = ModernJavaWorldData::readDataVersion(Path::join($path, "level.dat"));
		if($dataVersion < self::DATA_VERSION_1_13 && self::hasModernChunks($path)){
			//upstream's Anvil provider would read none of these chunks and the world would come out empty
			throw new UnsupportedWorldFormatException("This world's level.dat has no usable DataVersion, but its chunks are in the Java 1.18+ format. Open the world once in Java so that level.dat is written again, then import it.");
		}
		$kind = self::classify($dataVersion, $experimentalModernImport);
		if($kind === "legacy"){
			return new Anvil($path, $logger);
		}
		if($kind !== "modern"){
			throw new UnsupportedWorldFormatException($kind);
		}

		try{
			$mappings = JavaBlockMappings::get();
		}catch(\RuntimeException $e){
			throw new UnsupportedWorldFormatException("The Java import data (resources/fenix-java/java-blocks.nbt) cannot be read: " . $e->getMessage(), 0, $e);
		}
		$kind = self::classify($dataVersion, $experimentalModernImport, $mappings->getMaxDataVersion(), $mappings->getJavaVersion());
		if($kind !== "modern"){
			throw new UnsupportedWorldFormatException($kind);
		}
		$logger->warning("Importing a Java Edition world (data version $dataVersion) with the EXPERIMENTAL importer: blocks (with all their states) and biomes of the Overworld are converted. " .
			"Block entities and entities are NOT converted yet (beds lose their colour, flower pots come out empty, chests are empty and cannot be used, signs and banners are blank), nor are players' inventories and positions (playerdata), the Nether and the End. " .
			"The original world is not written to; it is moved to the backups folder when the conversion has finished.");
		return new ModernJavaAnvil($path, $logger, $mappings);
	}

	/**
	 * Worlds in a read-only format (Anvil, McRegion, PMAnvil) are converted as soon as they load by upstream's
	 * FormatConverter, which deletes "<world>_converted" first and, if moving the finished world fails, copies the
	 * world folder to the backups and deletes it. Filesystem::recursiveUnlink() and recursiveCopy() follow links to
	 * folders (symbolic links and Windows junctions), so a world download that brings such a link along could make the
	 * conversion read or delete files anywhere the server may. Every such case is refused before anything happens.
	 *
	 * @throws UnsupportedWorldFormatException
	 */
	public static function checkBeforeConversion(string $path) : void{
		$problem = self::findConversionProblem($path);
		if($problem !== null){
			throw new UnsupportedWorldFormatException($problem);
		}
	}

	/**
	 * The reason a world must not be converted (see checkBeforeConversion()), or null.
	 */
	public static function findConversionProblem(string $path) : ?string{
		$world = rtrim($path, "/\\");
		$name = JavaBlockStateTranslator::printable(basename($world));
		$afterwards = "Worlds in an old format are converted when they load, and the converter follows links, so it could read or delete files outside the world.";

		$problem = self::describeOwnFolder($world);
		if($problem !== null){
			return "The world folder \"$name\" $problem. $afterwards Put a plain copy of the world in its place and start the server again.";
		}
		$unsafe = self::findUnsafeEntry($world);
		if($unsafe !== null){
			return "The world folder \"$name\" contains $unsafe. $afterwards Remove it (or copy the world again without it) and start the server again.";
		}

		//the converter deletes this folder (an earlier, interrupted conversion) before it starts
		$converted = $world . "_converted";
		if(is_link($converted) || file_exists($converted)){
			$problem = self::describeOwnFolder($converted);
			if($problem === null && is_dir($converted)){
				$unsafe = self::findUnsafeEntry($converted);
				$problem = $unsafe !== null ? "contains $unsafe" : null;
			}
			if($problem !== null){
				return "Next to the world \"$name\" there is \"{$name}_converted\", which $problem. The converter deletes that folder before it starts, so the world is not converted. " .
					"Delete \"{$name}_converted\" (if it is a link or junction, delete only the link) and start the server again.";
			}
		}

		//the converter moves the world to <data>/backups/worlds/<name>, or copies it there; a real folder there is fine (it picks another name)
		$backup = Path::join(dirname($world, 2), "backups", "worlds", basename($world));
		if(is_link($backup) || (file_exists($backup) && self::describeOwnFolder($backup) !== null)){
			return "The backup of the world \"$name\" would go to backups/worlds/$name, which is a link or junction. Delete that link and start the server again.";
		}
		return null;
	}

	/**
	 * Why $folder is not a plain file or folder of its own parent folder (a symbolic link, a junction, a special file),
	 * or null if it is one.
	 */
	private static function describeOwnFolder(string $folder) : ?string{
		if(is_link($folder)){
			return "is a symbolic link";
		}
		if(is_file($folder)){
			return null;
		}
		if(!is_dir($folder)){
			//PHP on Windows reports a junction as neither a file nor a folder
			return "is a junction or a special file, not a plain folder";
		}
		$real = realpath($folder);
		$parentReal = realpath(dirname($folder));
		if($real === false || $parentReal === false || dirname($real) !== $parentReal || strcasecmp(basename($real), basename($folder)) !== 0){
			return "leads to another folder (a link or junction)";
		}
		return null;
	}

	/**
	 * Describes the first entry of the world folder that is not a plain file or folder inside it (a symbolic link, a
	 * link to a folder outside the world, a FIFO, a device, ...), or returns null if there is none. Links are not
	 * followed.
	 */
	public static function findUnsafeEntry(string $root) : ?string{
		$rootReal = realpath($root);
		if($rootReal === false){
			return "a folder that cannot be read";
		}
		/** @var list<array{string, int}> $stack */
		$stack = [[$root, 0]];
		$entries = 0;
		while(count($stack) > 0){
			$next = array_pop($stack);
			$directory = $next[0];
			$depth = $next[1];
			$list = @scandir($directory);
			if($list === false){
				return "a folder that cannot be read (" . self::describe($root, $directory) . ")";
			}
			foreach($list as $entry){
				if($entry === "." || $entry === ".."){
					continue;
				}
				if(++$entries > self::MAX_FOLDER_ENTRIES){
					return "more than " . self::MAX_FOLDER_ENTRIES . " files";
				}
				$entryPath = $directory . DIRECTORY_SEPARATOR . $entry;
				if(is_link($entryPath)){
					return "a symbolic link (" . self::describe($root, $entryPath) . ")";
				}
				if(is_dir($entryPath)){
					$real = realpath($entryPath);
					if($real === false || !str_starts_with($real . DIRECTORY_SEPARATOR, $rootReal . DIRECTORY_SEPARATOR)){
						return "a link to a folder outside the world (" . self::describe($root, $entryPath) . ")";
					}
					if($depth + 1 > self::MAX_FOLDER_DEPTH){
						return "folders nested more than " . self::MAX_FOLDER_DEPTH . " levels deep";
					}
					$stack[] = [$entryPath, $depth + 1];
				}elseif(!is_file($entryPath)){
					return "something that is neither a file nor a folder (" . self::describe($root, $entryPath) . ")";
				}
			}
		}
		return null;
	}

	private static function describe(string $root, string $path) : string{
		return JavaBlockStateTranslator::printable(substr($path, strlen($root) + 1));
	}

	/**
	 * Whether the first chunks found in the region folder are in the Java 1.18+ format.
	 */
	private static function hasModernChunks(string $path) : bool{
		$regions = @scandir(Path::join($path, "region"));
		$probed = 0;
		foreach($regions === false ? [] : $regions as $entry){
			if(preg_match('/^r\.(-?\d{1,6})\.(-?\d{1,6})\.mca$/D', $entry, $matches) !== 1){
				continue;
			}
			if(++$probed > self::PROBED_REGIONS){
				break;
			}
			try{
				$region = JavaRegionReader::open(Path::join($path, "region", $entry));
				for($index = 0; $index < 1024; ++$index){
					if($region->hasChunk($index & 31, $index >> 5)){
						$nbt = $region->readChunk($index & 31, $index >> 5, ((int) $matches[1] << 5) | ($index & 31), ((int) $matches[2] << 5) | ($index >> 5));
						$root = $nbt !== null ? JavaNbtReader::read($nbt, ["sections", "DataVersion"])->mustGetCompoundTag() : null;
						$version = $root?->getTag("DataVersion");
						return $root !== null && ($root->getTag("sections") !== null || ($version instanceof IntTag && $version->getValue() >= self::DATA_VERSION_1_18));
					}
				}
			}catch(\RuntimeException | CorruptedChunkException | CorruptedRegionException){
				//cannot tell from this region
			}
		}
		return false;
	}

	/**
	 * Returns "legacy", "modern" or the reason the world cannot be opened.
	 */
	public static function classify(int $dataVersion, bool $experimentalModernImport, int $maxDataVersion = PHP_INT_MAX, string $maxJavaVersion = "") : string{
		if($dataVersion < self::DATA_VERSION_1_13){
			return "legacy";
		}
		if($dataVersion < self::DATA_VERSION_1_18){
			if($dataVersion >= self::DATA_VERSION_1_18_FIRST_SNAPSHOT){
				return "This Java Edition world (data version $dataVersion) was saved by a 1.18 snapshot or pre-release. Open it once in Java 1.18 or newer, then import it.";
			}
			return "This Java Edition world (data version $dataVersion, Minecraft 1.13-1.17) uses a chunk format that cannot be imported. Convert it with a tool such as Chunker or Amulet first.";
		}
		if($dataVersion > $maxDataVersion){
			return "This Java Edition world (data version $dataVersion) was saved by a newer Minecraft than this importer knows (Java $maxJavaVersion, data version $maxDataVersion). Update PocketMine-Fenix, or convert the world with a tool such as Chunker or Amulet.";
		}
		if(!$experimentalModernImport){
			return "This is a Java Edition 1.18+ world (data version $dataVersion). Importing such worlds is experimental: set " . self::CONFIG_EXPERIMENTAL_IMPORT . " to true in pocketmine.yml to try it, or convert the world with a tool such as Chunker or Amulet.";
		}
		return "modern";
	}
}
