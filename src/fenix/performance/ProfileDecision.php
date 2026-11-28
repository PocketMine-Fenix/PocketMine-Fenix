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
 * What happened to one profile setting on this server.
 */
final class ProfileDecision{
	/** The owner's file has no value or exactly the value Fenix ships, so the profile value is used. */
	public const APPLIED = "applied";
	/** The owner's file has a different value; the owner's value wins. */
	public const KEPT = "kept";
	/** The value was given on the command line (--key=value), which always wins. */
	public const COMMAND_LINE = "command-line";
	/** The owner listed this key in performance-profile-keep, so the profile never touches it. */
	public const EXCLUDED = "excluded";

	public function __construct(
		private ProfileSetting $setting,
		private string $status,
		private mixed $fileValue,
		private mixed $defaultValue,
		private mixed $effectiveValue
	){}

	public function getSetting() : ProfileSetting{ return $this->setting; }

	public function getStatus() : string{ return $this->status; }

	public function isApplied() : bool{ return $this->status === self::APPLIED; }

	/** Value currently written in the owner's file (null when the key is missing). */
	public function getFileValue() : mixed{ return $this->fileValue; }

	/** Value Fenix ships when no profile is used. */
	public function getDefaultValue() : mixed{ return $this->defaultValue; }

	/**
	 * Value the server uses when the decision is APPLIED. Usually the profile value; for a worker cap it is
	 * min(what auto gives on this machine, the profile value).
	 */
	public function getEffectiveValue() : mixed{ return $this->effectiveValue; }
}
