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

namespace pocketmine\fenix;

/**
 * PocketMine-Fenix's own release number. It is independent of upstream's VersionInfo::BASE_VERSION (which follows
 * NetherGamesMC/Axolotl-PM and is what plugins see), so that a Fenix-only fix can be released and offered by the
 * updater without waiting for an upstream version bump.
 *
 * The release workflow (build/fenix-release.php) checks that the pushed tag equals RELEASE and builds the phar with
 * IS_DEVELOPMENT_BUILD set to false.
 */
final class FenixVersion{
	public const RELEASE = "5.49.0";
	public const IS_DEVELOPMENT_BUILD = true;

	private function __construct(){
		//NOOP
	}

	/**
	 * Metadata embedded in PocketMine-Fenix.phar by build/server-phar.php; the updater checks it before installing.
	 *
	 * @return array<string, string|bool>
	 */
	public static function pharMetadata() : array{
		return [
			"fenix_release" => self::RELEASE,
			"fenix_development_build" => self::IS_DEVELOPMENT_BUILD,
		];
	}
}
