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

namespace pocketmine\fenix\performance;

/**
 * What happened to one profile setting on this server: applied, or not applied because the owner chose a value.
 */
final class ProfileDecision{
	/** The owner's file still has the Fenix default (or no value), so the profile value is used. */
	public const APPLIED = "applied";
	/** The owner changed this value by hand; their value wins and the profile leaves it alone. */
	public const KEPT = "kept";
	/** The value was given on the command line (--key=value), which always wins. */
	public const COMMAND_LINE = "command-line";

	public function __construct(
		private ProfileSetting $setting,
		private string $status,
		private mixed $fileValue,
		private mixed $defaultValue
	){}

	public function getSetting() : ProfileSetting{ return $this->setting; }

	public function getStatus() : string{ return $this->status; }

	public function isApplied() : bool{ return $this->status === self::APPLIED; }

	/** Value currently written in the owner's file (null when the key is missing). */
	public function getFileValue() : mixed{ return $this->fileValue; }

	/** Value Fenix ships when no profile is used. */
	public function getDefaultValue() : mixed{ return $this->defaultValue; }
}
