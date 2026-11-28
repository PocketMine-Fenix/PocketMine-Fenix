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

namespace fenixtest\nntimeout;

use pocketmine\network\mcpe\nethernet\NetherNetTransport;
use pocketmine\plugin\PluginBase;
use function is_float;
use function is_int;

/**
 * Test only (see TESTING.md, section 7): sets NetherNet's data channel timeout, 5 s by default, so that joins can be
 * compared with a longer one. Not for production servers.
 */
final class Main extends PluginBase{

	protected function onEnable() : void{
		$this->saveDefaultConfig();
		$value = $this->getConfig()->get("channel-timeout", 15.0);
		$seconds = is_int($value) || is_float($value) ? (float) $value : 15.0;
		$transport = $this->getServer()->getNetwork()->getTransport(NetherNetTransport::NAME);
		if(!$transport instanceof NetherNetTransport){
			$this->getLogger()->warning("NetherNet is not registered; nothing to configure");
			return;
		}
		$transport->setConfigurator(new ChannelTimeoutConfigurator($seconds));
		$this->getLogger()->notice("NetherNet data channel timeout set to $seconds s (default 5 s)");
	}
}
