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

use pocketmine\world\format\io\exception\CorruptedWorldException;
use pocketmine\world\format\io\exception\UnsupportedWorldFormatException;
use pocketmine\world\format\io\ReadOnlyWorldProviderManagerEntry;
use pocketmine\world\format\io\region\Anvil;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\format\io\WorldProviderManager;
use Symfony\Component\Filesystem\Path;

/**
 * PocketMine-Fenix: decides which provider opens a Java Edition (Anvil) world, by its level.dat data version.
 *
 * - before 1.13 (data version < 1451): upstream's Anvil provider, unchanged;
 * - 1.18 and newer (data version >= 2860): the experimental ModernJavaAnvil, only if
 *   level-settings.experimental-java-import is enabled in pocketmine.yml;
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
		$kind = self::classify($dataVersion, $experimentalModernImport);
		if($kind === "legacy"){
			return new Anvil($path, $logger);
		}
		if($kind === "modern"){
			$logger->warning("Importing a Java Edition 1.18+ world with the EXPERIMENTAL importer: blocks are matched by name only and anything else becomes air; entities and block entities are not imported. Keep a backup of the original world.");
			return new ModernJavaAnvil($path, $logger);
		}
		throw new UnsupportedWorldFormatException($kind);
	}

	/**
	 * Returns "legacy", "modern" or the reason the world cannot be opened.
	 */
	public static function classify(int $dataVersion, bool $experimentalModernImport) : string{
		if($dataVersion < self::DATA_VERSION_1_13){
			return "legacy";
		}
		if($dataVersion < self::DATA_VERSION_1_18){
			return "This Java Edition world (data version $dataVersion, Minecraft 1.13-1.17) uses a chunk format that cannot be imported. Convert it with a tool such as Chunker or Amulet first.";
		}
		if(!$experimentalModernImport){
			return "This is a Java Edition 1.18+ world (data version $dataVersion). Importing such worlds is experimental: set " . self::CONFIG_EXPERIMENTAL_IMPORT . " to true in pocketmine.yml to try it, or convert the world with a tool such as Chunker or Amulet.";
		}
		return "modern";
	}
}
