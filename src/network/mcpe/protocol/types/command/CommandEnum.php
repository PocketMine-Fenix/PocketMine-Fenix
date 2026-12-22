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

namespace pocketmine\network\mcpe\protocol\types\command;

use function array_map;
use function array_values;

/**
 * BedrockProtocol split this class into CommandHardEnum and CommandSoftEnum in October 2025. Plugins with a copy of the
 * Commando library from before that still create it, so it has to exist under its old name.
 *
 * Delete it, and src/fenix/compat/LegacyCommandList.php, when old copies of Commando no longer matter or when the
 * library has a class with this name again.
 */
class CommandEnum extends CommandHardEnum{
	/** Commando gives enums a new name by writing to a private property of this class called exactly "enumName" */
	private string $enumName;

	/**
	 * @param string[] $enumValues
	 */
	public function __construct(string $enumName, array $enumValues, private bool $isSoft = false){
		//the old class accepted numeric values
		parent::__construct($enumName, array_values(array_map(static fn(string|int $value) : string => (string) $value, $enumValues)));
		$this->enumName = $enumName;
	}

	public function getName() : string{
		return $this->enumName;
	}

	public function isSoft() : bool{
		return $this->isSoft;
	}
}
