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

namespace pocketmine\fenix\multiversion;

/**
 * Baseline of real item translation bugs found by {@see TranslationSanityTest}, in code this suite does not own
 * (upstream src/network/mcpe/convert). Cases listed here are reported as incomplete instead of failing.
 *
 * Regenerate after fixing: run the suite with MULTIVERSION_STRICT_KNOWN_BUGS=1, delete the entries it reports as stale.
 *
 * The "is not a blockitem" baseline (NetherGamesMC/PocketMine-MP issue #635: 113 items and blocks renamed after 1.20.0 to
 * 1.21.100 were rejected when older clients sent them back) was removed after the upstream sync to 5.53.1, which fixed it
 * (825b15d0c "Load the block item ID map of the client's protocol", 037e95b46 "Send blocks that older protocols know
 * as plain items without a block"). A regression now fails TranslationSanityTest.
 */
final class KnownTranslationBugs{

	public const OMINOUS_BANNER_REASON =
		"Ominous banners come back from netItemStackToCore() as a plain Banner on every protocol (including the current one): " .
		"the ominous variant is lost in the network -> core direction. Not multiversion-specific, but a real round-trip loss. " .
		"Present upstream (NetherGamesMC/PocketMine-MP). It is in the translation code, not the protocol library, so none of the " .
		"NetherGamesMC/BedrockProtocol pull requests #128-#132 covers it, and no upstream issue or pull request is linked to it here yet.";

	/**
	 * Items that deserialize to a different item type (not the documented fallback) on every protocol.
	 *
	 * @phpstan-var list<string>
	 */
	public const WRONG_ITEM_ALL_PROTOCOLS = [
		"item:OMINOUS_BANNER",
		"block:OMINOUS_BANNER",
		"block:OMINOUS_WALL_BANNER",
	];
}
