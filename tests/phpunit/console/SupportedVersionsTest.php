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

namespace pocketmine\console;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use function str_starts_with;

final class SupportedVersionsTest extends TestCase{

	public function testEveryAcceptedProtocolHasAName() : void{
		foreach(ProtocolInfo::ACCEPTED_PROTOCOL as $protocol){
			self::assertFalse(str_starts_with(SupportedVersions::getVersionName($protocol), "protocol "), "Protocol $protocol has no PROTOCOL_X_Y_Z constant");
		}
	}

	public function testCurrentProtocolUsesNetworkVersion() : void{
		self::assertSame(ProtocolInfo::MINECRAFT_VERSION_NETWORK, SupportedVersions::getVersionName(ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testDescribeRange() : void{
		self::assertSame("1.20.0 - 1.21.0", SupportedVersions::describeRange([ProtocolInfo::PROTOCOL_1_21_0, ProtocolInfo::PROTOCOL_1_20_0]));
		self::assertSame("1.21.0", SupportedVersions::describeRange([ProtocolInfo::PROTOCOL_1_21_0]));
		self::assertSame("-", SupportedVersions::describeRange([]));
		self::assertSame("protocol 1", SupportedVersions::getVersionName(1));
	}
}
