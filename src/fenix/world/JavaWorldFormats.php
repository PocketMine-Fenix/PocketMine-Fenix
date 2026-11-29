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

use pocketmine\world\format\io\exception\CorruptedWorldException;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use pocketmine\world\format\io\ReadOnlyWorldProviderManagerEntry;
use pocketmine\world\format\io\region\Anvil;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\format\io\WorldProviderManager;
use Symfony\Component\Filesystem\Path;
use const PHP_INT_MAX;

/**
 * PocketMine-Fenix: decides which provider opens a Java Edition (Anvil) world, by its level.dat data version.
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

	private function __construct(){
		//NOOP
	}

	public static function register(WorldProviderManager $manager, bool $experimentalModernImport) : void{
		$manager->addProvider(new ReadOnlyWorldProviderManagerEntry(
			Anvil::isValid(...),
			static fn(string $path, \Logger $logger) : WorldProvider => self::open($path, $logger, $experimentalModernImport)
		), "anvil", overwrite: true);
	}

	/**
	 * @throws CorruptedWorldException
	 * @throws UnsupportedWorldFormatException
	 */
	public static function open(string $path, \Logger $logger, bool $experimentalModernImport) : WorldProvider{
		$dataVersion = ModernJavaWorldData::readDataVersion(Path::join($path, "level.dat"));
		$mappings = $dataVersion >= self::DATA_VERSION_1_18 ? JavaBlockMappings::get() : null;
		$kind = self::classify($dataVersion, $experimentalModernImport, $mappings?->getMaxDataVersion() ?? PHP_INT_MAX, $mappings?->getJavaVersion() ?? "");
		if($kind === "legacy"){
			return new Anvil($path, $logger);
		}
		if($kind === "modern"){
			$logger->warning("Importing a Java Edition world (data version $dataVersion) with the EXPERIMENTAL importer: blocks (with all their states) and biomes are converted. " .
				"Block entities (chest contents, signs, banners, ...) and entities are NOT converted yet. The original world is not modified; it is moved to the backups folder when the conversion has finished.");
			return new ModernJavaAnvil($path, $logger, $mappings);
		}
		throw new UnsupportedWorldFormatException($kind);
	}

	/**
	 * Returns "legacy", "modern" or the reason the world cannot be opened.
	 */
	public static function classify(int $dataVersion, bool $experimentalModernImport, int $maxDataVersion = PHP_INT_MAX, string $maxJavaVersion = "") : string{
		if($dataVersion < self::DATA_VERSION_1_13){
			return "legacy";
		}
		if($dataVersion < self::DATA_VERSION_1_18){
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
